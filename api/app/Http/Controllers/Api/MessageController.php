<?php

namespace App\Http\Controllers\Api;

use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;
use App\Models\Attachment;
use App\Models\Call;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\Notification;
use App\Models\Project;
use App\Models\User;
use App\Services\MessageChannel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * メッセージ（§31）。置き場所はプロジェクトか「なんでも相談」（顧客 1 人と developer の 1 対 1）。
 * 誰が見られる・書ける・知らせるかの判定は MessageChannel にまとめてある。
 */
class MessageController extends Controller
{
    /** 一度に返す、いちばん上の段のメッセージの数（返信はその下に付いてくる）。 */
    private const PAGE = 200;

    public function index(Request $request, Project $project)
    {
        return $this->list($request, MessageChannel::forProject($project));
    }

    public function store(Request $request, Project $project)
    {
        return $this->post($request, MessageChannel::forProject($project));
    }

    public function dmIndex(Request $request, User $user)
    {
        return $this->list($request, $this->dmChannel($request, $user));
    }

    public function dmStore(Request $request, User $user)
    {
        return $this->post($request, $this->dmChannel($request, $user));
    }

    /** 自分のメッセージを直す（送ってから config('messages.edit_window_hours') 時間まで）。 */
    public function update(Request $request, Message $message)
    {
        $user = $request->user();
        $this->assertVisible($request, $message);

        abort_unless($message->user_id === $user->id && $message->kind === 'text', 403, 'Forbidden');
        if ($message->created_at->lt(now()->subHours(config('messages.edit_window_hours')))) {
            return response()->json(['message' => 'This message can no longer be edited.', 'edit_expired' => true], 422);
        }
        abort_unless($message->channel()->canPost($user), 403, 'Forbidden');

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:'.config('messages.max_body')],
        ]);
        $body = trim((string) ($validated['body'] ?? ''));
        if ($body === '' && ! $message->attachments()->exists()) {
            throw ValidationException::withMessages(['body' => 'The message is empty.']);
        }

        if ($body !== $message->body) {
            $message->update(['body' => $body, 'edited_at' => now()]);
        }

        return new MessageResource($this->loaded($message));
    }

    /** リアクション（👍 ✅ 👀）を付ける・外す。同じものをもう一度押すと外れる。 */
    public function react(Request $request, Message $message)
    {
        $user = $request->user();
        $this->assertVisible($request, $message);
        abort_unless($message->kind === 'text', 422);

        $validated = $request->validate([
            'emoji' => ['required', 'string', 'in:'.implode(',', array_keys(config('messages.reactions')))],
        ]);

        $existing = MessageReaction::where([
            'message_id' => $message->id,
            'user_id' => $user->id,
            'emoji' => $validated['emoji'],
        ])->first();

        $existing
            ? $existing->delete()
            : MessageReaction::create(['message_id' => $message->id, 'user_id' => $user->id, 'emoji' => $validated['emoji']]);

        return new MessageResource($this->loaded($message));
    }

    /**
     * 「なんでも相談」のやり取りをプロジェクトへ移す（developer だけ）。返信も一緒に移り、
     * 相談の側には「〇〇へ移しました」の目印を残す。移した先では、その会社のほかの担当者にも見える。
     */
    public function move(Request $request, Message $message)
    {
        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
        ]);

        if (! $message->dm_user_id || $message->parent_id || $message->kind !== 'text') {
            return response()->json(['message' => 'Only a conversation started in the direct chat can be moved.'], 422);
        }

        $client = $message->dmUser;
        $project = Project::findOrFail($validated['project_id']);
        // 相手の顧客が見られないプロジェクトへは移さない（移した途端に本人が読めなくなるため）。
        if (! $client->companies()->whereKey($project->company_id)->exists()) {
            return response()->json(['message' => 'That project belongs to another company.'], 422);
        }

        $ids = collect([$message->id]);
        $level = collect([$message->id]);
        while ($level->isNotEmpty()) {
            $level = Message::whereIn('parent_id', $level)->pluck('id');
            $ids = $ids->merge($level);
        }

        DB::transaction(function () use ($ids, $message, $project, $request) {
            Message::whereIn('id', $ids)->update(['project_id' => $project->id, 'dm_user_id' => null]);

            Message::create([
                'dm_user_id' => $message->dm_user_id,
                'user_id' => $request->user()->id,
                'kind' => 'moved',
                'body' => '',
                'meta' => ['project_id' => $project->id, 'project_title' => $project->title, 'count' => $ids->count()],
            ])->forceFill(['created_at' => $message->created_at])->save();
        });

        return response()->json(['moved' => $ids->count(), 'project_id' => $project->id]);
    }

    /**
     * 左の一覧：「なんでも相談」とプロジェクト。未読の数と、最後のメッセージの抜粋つき。
     * 顧客：自分の「なんでも相談」＋自社のプロジェクト。developer：顧客ごとの「なんでも相談」＋全プロジェクト。
     */
    public function conversations(Request $request)
    {
        $user = $request->user();
        $items = [];

        if ($user->role === 'developer') {
            $clients = User::where('role', 'client')->with('companies')->orderBy('name')->get();
            foreach ($clients as $client) {
                $row = $this->summary(MessageChannel::forDm($client), $user);
                // 利用を止めた人は、記録が残っているときだけ出す。
                if ($client->isDeactivated() && ! $row['last']) {
                    continue;
                }
                $items[] = $row + [
                    'title' => $client->name,
                    'subtitle' => $client->companies->pluck('name')->implode(', '),
                    // 「プロジェクトへ移す」「依頼にする」で選べる会社。
                    'companies' => $client->companies->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
                    'deactivated' => $client->isDeactivated(),
                ];
            }
            $projects = Project::with('company')->get();
        } else {
            $items[] = $this->summary(MessageChannel::forDm($user), $user) + [
                'title' => null,
                'subtitle' => null,
                'deactivated' => false,
            ];
            $projects = Project::with('company')
                ->whereIn('company_id', $user->companies()->pluck('companies.id'))
                ->get();
        }

        foreach ($projects as $project) {
            $items[] = $this->summary(MessageChannel::forProject($project), $user) + [
                'title' => $project->title,
                'subtitle' => $project->company?->name,
                'company_id' => $project->company_id,
                'deactivated' => false,
            ];
        }

        return response()->json([
            'data' => $items,
            'meta' => $this->limits(),
        ]);
    }

    /** 添付ファイルを受け取る。画面は Authorization 付きで blob として読み、そこで表示する。 */
    public function attachment(Request $request, Attachment $attachment)
    {
        $message = $attachment->attachable;
        abort_unless($message instanceof Message && $message->channel()->canView($request->user()), 404);

        $disk = Storage::disk(Attachment::DISK);
        abort_unless($disk->exists($attachment->path), 404);

        return $disk->download($attachment->path, $attachment->filename, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            // 直接開かれても、その場で中身が動かないように（画面は blob にしてから見せる）。
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    // ------------------------------------------------------------------

    private function dmChannel(Request $request, User $user): MessageChannel
    {
        $channel = MessageChannel::forDm($user);
        // 見られない相手のときは、その人がいるかどうかも分からないように 404 にする。
        abort_unless($channel->canView($request->user()), 404);

        return $channel;
    }

    private function assertVisible(Request $request, Message $message): void
    {
        abort_unless($message->channel()->canView($request->user()), 404);
    }

    private function list(Request $request, MessageChannel $channel)
    {
        $user = $request->user();
        $lastRead = $channel->lastReadId($user);

        // ?peek=1 は件数だけ見たいとき（プロジェクトの概要など）。読んだことにはしない。
        if (! $request->boolean('peek')) {
            $channel->markNotificationsRead($user);
            $channel->markRead($user);
        }

        $messages = $channel->messages()
            ->whereNull('parent_id')
            ->with($this->relations())
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::PAGE)
            ->get()
            ->reverse()
            ->values();

        $this->attachCalls($messages);

        return MessageResource::collection($messages)->additional([
            'meta' => [
                'channel' => $channel->key(),
                'last_read_id' => $lastRead,
                'can_post' => $channel->canPost($user),
            ] + $this->limits(),
        ]);
    }

    private function post(Request $request, MessageChannel $channel)
    {
        $user = $request->user();
        $limits = config('messages.attachments');

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:'.config('messages.max_body')],
            'parent_id' => ['nullable', 'integer'],
            'files' => ['nullable', 'array', 'max:'.$limits['max_files']],
            'files.*' => [
                'file',
                'max:'.$limits['max_file_kb'],
                'mimes:'.implode(',', $limits['mimes']),
                'mimetypes:'.implode(',', $limits['mimetypes']),
            ],
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        /** @var UploadedFile[] $files */
        $files = $request->file('files', []);
        if ($body === '' && count($files) === 0) {
            throw ValidationException::withMessages(['body' => 'The message is empty.']);
        }

        if (! $channel->canPost($user)) {
            return response()->json(['message' => 'This conversation is closed.'], 422);
        }

        // 1 人が送ったファイルの合計の上限。
        $incoming = array_sum(array_map(fn (UploadedFile $f) => $f->getSize(), $files));
        if ($incoming > 0) {
            $used = (int) Attachment::where('uploaded_by', $user->id)->sum('size');
            if ($used + $incoming > $limits['quota_mb'] * 1024 * 1024) {
                return response()->json(['message' => 'Attachment storage limit reached.', 'attachment_quota' => true], 422);
            }
        }

        $parentId = $validated['parent_id'] ?? null;
        // 返信の深さは 2 段まで（いちばん上 → 返信 → 返信への返信）。3 段目への返信は 2 段目に付ける。
        if ($parentId) {
            $parent = $channel->messages()->where('kind', 'text')->findOrFail($parentId);
            if ($parent->parent_id) {
                $grandparent = Message::find($parent->parent_id);
                if ($grandparent && $grandparent->parent_id) {
                    $parentId = $parent->parent_id;
                }
            }
        }

        $stored = [];
        try {
            $message = DB::transaction(function () use ($channel, $user, $parentId, $body, $files, &$stored) {
                $message = Message::create($channel->attributes() + [
                    'user_id' => $user->id,
                    'parent_id' => $parentId,
                    'kind' => 'text',
                    'body' => $body,
                ]);

                foreach ($files as $file) {
                    // 保存名はランダム（拡張子は中身から判定）。元の名前は表示用に別に持つ。
                    $path = $file->store('attachments/'.now()->format('Y/m'), Attachment::DISK);
                    if (! $path) {
                        throw new \RuntimeException('Could not store the attachment.');
                    }
                    $stored[] = $path;
                    $message->attachments()->create([
                        'filename' => $this->safeFilename($file->getClientOriginalName()),
                        'path' => $path,
                        'size' => $file->getSize(),
                        'mime_type' => $file->getMimeType(),
                        'uploaded_by' => $user->id,
                    ]);
                }

                return $message;
            });
        } catch (Throwable $e) {
            Storage::disk(Attachment::DISK)->delete($stored);
            throw $e;
        }

        $message = $this->loaded($message);

        if ($channel->isDm()) {
            // 1 対 1 の相談は放送しない（購読の仕組みがプロジェクト単位のため）。画面は定期的に読み直す。
        } else {
            broadcast(new MessageSent($message))->toOthers();
        }

        $this->notify($channel, $user, $message);

        return new MessageResource($message);
    }

    private function notify(MessageChannel $channel, User $sender, Message $message): void
    {
        $excerpt = $message->body !== ''
            ? Str::limit(preg_replace('/\s+/u', ' ', $message->body), 80)
            : '📎 '.$message->attachments->pluck('filename')->implode(', ');

        foreach ($channel->recipientIds($sender) as $userId) {
            Notification::create([
                'user_id' => $userId,
                'type' => $channel->isDm() ? 'dm_received' : 'message_received',
                'data' => [
                    'message_id' => $message->id,
                    'sender_name' => $sender->name,
                    'excerpt' => Str::limit($excerpt, 80),
                ] + ($channel->isDm()
                    ? ['dm_user_id' => $channel->dmUser->id]
                    : ['project_id' => $channel->project->id, 'project_title' => $channel->project->title]),
            ]);
        }
    }

    private function summary(MessageChannel $channel, User $user): array
    {
        $last = $channel->messages()->with(['user', 'attachments'])->latest('id')->first();

        return [
            'key' => $channel->key(),
            'kind' => $channel->kind,
            'id' => $channel->id(),
            'unread' => $channel->unreadCount($user),
            'last' => $last ? [
                'id' => $last->id,
                'kind' => $last->kind,
                // 目印（移しました・ミーティング）には本文が無い。画面が種類から言葉を作る。
                'excerpt' => in_array($last->kind, ['moved', 'call'], true)
                    ? ''
                    : ($last->body !== '' ? Str::limit(preg_replace('/\s+/u', ' ', $last->body), 80) : '📎 '.$last->attachments->pluck('filename')->implode(', ')),
                'user_name' => $last->user?->name,
                'mine' => $last->user_id === $user->id,
                'created_at' => $last->created_at,
            ] : null,
        ];
    }

    private function limits(): array
    {
        $a = config('messages.attachments');

        return [
            'max_file_kb' => $a['max_file_kb'],
            'max_files' => $a['max_files'],
            'accept' => $a['mimetypes'],
            'edit_window_hours' => config('messages.edit_window_hours'),
            'reactions' => config('messages.reactions'),
        ];
    }

    private function relations(): array
    {
        $one = ['user', 'attachments', 'reactions.user'];

        return [
            ...$one,
            ...array_map(fn ($r) => "replies.$r", $one),
            ...array_map(fn ($r) => "replies.replies.$r", $one),
        ];
    }

    /**
     * ミーティングの目印（kind=call）に、その通話をまとめて読み込む（1 通ずつ引かない）。
     * 目印はいちばん上の段にしか作られない。
     */
    private function attachCalls(iterable $messages): void
    {
        $marks = collect($messages)->where('kind', 'call');
        if ($marks->isEmpty()) {
            return;
        }

        $calls = Call::with('participants')
            ->whereIn('id', $marks->map(fn (Message $m) => (int) ($m->meta['call_id'] ?? 0))->filter()->unique())
            ->get()
            ->keyBy('id');

        foreach ($marks as $mark) {
            $mark->setRelation('call', $calls->get((int) ($mark->meta['call_id'] ?? 0)));
        }
    }

    private function loaded(Message $message): Message
    {
        return $message->load($this->relations());
    }

    /** 表示用の元のファイル名。制御文字とパスを落とし、長さを切る。 */
    private function safeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F"]/u', '', $name) ?? '';
        $name = trim($name);

        return Str::limit($name !== '' ? $name : 'file', 150, '');
    }
}
