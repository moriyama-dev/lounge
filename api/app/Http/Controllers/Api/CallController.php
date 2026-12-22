<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CallParticipantResource;
use App\Http\Resources\CallResource;
use App\Http\Resources\UserResource;
use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\CallSignal;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Project;
use App\Models\User;
use App\Services\DemoMeetingGuard;
use App\Services\MessageChannel;
use App\Services\PushNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ミーティング（ビデオ通話）の「部屋」の管理。
 *
 * 通話の中身（映像・音声・画面共有・チャット）はブラウザ間の P2P で流れるので
 * サーバーは一切触らない。ここがやるのは部屋の作成・入退室・参加者名簿だけ。
 * SDP と ICE 候補の受け渡しは CallSignalController が担当する。
 *
 * WebSocket を使わずポーリングで組んであるのは、移行先の Dreamhost 共有ホスティングが
 * 常駐プロセスを持てないため。やり取りするのは接続確立の数秒間だけなので実用上足りる。
 *
 * 置き場所は 2 種類（§32）。プロジェクトと「なんでも相談」（顧客 1 人と developer の 1 対 1）。
 * 部屋を作る入口だけが置き場所ごとに分かれ（/projects/{project}/calls・/dm/{user}/calls）、
 * 作った後の操作は /calls/{call}/… の 1 組にまとめてある（…Call で終わるメソッド）。
 * /projects/{project}/calls/{call}/… は前からある入口で、同じ処理を呼ぶだけ
 * （端末に残っている古い画面と、届いている古い通知のリンクのために残す）。
 */
class CallController extends Controller
{
    /**
     * このプロジェクトの通話一覧。終わったものは直近だけ返す。
     */
    public function index(Project $project)
    {
        Call::sweepAbandoned();

        $calls = $project->calls()
            ->with(['creator', 'participants.user'])
            ->where(function ($q) {
                $q->whereIn('status', ['scheduled', 'live'])
                    ->orWhere('ended_at', '>=', now()->subDays(7));
            })
            // 進行中 → 予約 → 終了 の順。FIELD() は MySQL 専用で CI の SQLite で
            // 落ちるため、両方で動く CASE 式にしてある。
            ->orderByRaw("CASE status WHEN 'live' THEN 0 WHEN 'scheduled' THEN 1 ELSE 2 END")
            ->orderByRaw('COALESCE(scheduled_at, created_at) DESC')
            ->limit(50)
            ->get();

        return CallResource::collection($calls);
    }

    /**
     * 自分が呼ばれているミーティングの一覧（置き場所をまたいで）。メッセージの画面が、
     * 「進行中・予定」の帯と一覧に使う。終わったものは直近 2 週間だけ返す。
     */
    public function mine(Request $request)
    {
        $user = $request->user();

        // 放置された通話を閉じる。開いている画面が定期的に引くので、走らせるのは 30 秒に 1 回だけ。
        if (Cache::add('calls:sweep', 1, 30)) {
            Call::sweepAbandoned();
        }

        $calls = Call::query()
            ->with(['creator', 'participants.user', 'project', 'dmUser'])
            ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id)->whereNull('removed_at'))
            ->where(function ($q) {
                $q->whereIn('status', ['scheduled', 'live'])
                    ->orWhere('ended_at', '>=', now()->subDays(14));
            })
            ->orderByRaw("CASE status WHEN 'live' THEN 0 WHEN 'scheduled' THEN 1 ELSE 2 END")
            ->orderByRaw('COALESCE(scheduled_at, created_at) DESC')
            ->limit(40)
            ->get();

        return CallResource::collection($calls);
    }

    /**
     * 通話を作る。scheduled_at が無ければ即時呼び出し（作った瞬間から相手の画面が鳴る）。
     */
    public function store(Request $request, Project $project)
    {
        return $this->create($request, MessageChannel::forProject($project));
    }

    /** 「なんでも相談」から始める。{user} は相談の相手の顧客。 */
    public function dmStore(Request $request, User $user)
    {
        return $this->create($request, $this->dmChannel($request, $user));
    }

    /**
     * この通話に呼べる人。開発者（スタジオ側）と、案件を持つ会社の担当者。
     */
    public function invitees(Request $request, Project $project)
    {
        return UserResource::collection($this->invitableUsers(MessageChannel::forProject($project)));
    }

    public function dmInvitees(Request $request, User $user)
    {
        return UserResource::collection($this->invitableUsers($this->dmChannel($request, $user)));
    }

    // ------------------------------------------------------------------
    // 前からある入口（/projects/{project}/calls/{call}/…）。project.access と scopeBindings を
    // 通ったうえで、下の共通の処理を呼ぶ。

    public function show(Request $request, Project $project, Call $call)
    {
        return $this->showCall($request, $call);
    }

    public function join(Request $request, Project $project, Call $call)
    {
        return $this->joinCall($request, $call);
    }

    public function heartbeat(Request $request, Project $project, Call $call)
    {
        return $this->heartbeatCall($request, $call);
    }

    public function leave(Request $request, Project $project, Call $call)
    {
        return $this->leaveCall($request, $call);
    }

    public function decline(Request $request, Project $project, Call $call)
    {
        return $this->declineCall($request, $call);
    }

    public function end(Request $request, Project $project, Call $call)
    {
        return $this->endCall($request, $call);
    }

    // ------------------------------------------------------------------
    // 共通の入口（/calls/{call}/…）。置き場所を見られるか・呼ばれているかは、ここで確かめる。

    public function showCall(Request $request, Call $call)
    {
        $this->assertParticipant($request, $call);
        $this->assertChannelVisible($request, $call);

        $call->load(['creator', 'participants.user', 'project', 'dmUser']);

        return new CallResource($call);
    }

    /**
     * 入室。ここで初めて status が live になる（予約通話の場合）。
     */
    public function joinCall(Request $request, Call $call)
    {
        $participant = $this->assertParticipant($request, $call);
        $this->assertChannelVisible($request, $call);

        if ($call->isOver()) {
            return response()->json(['message' => 'この通話は終了しています。'], 409);
        }

        // デモだけ: ほかの訪問者とつながらないように、同じネットワークの端末だけを通す（§32-9）。
        if (! DemoMeetingGuard::admit($call, $request)) {
            return DemoMeetingGuard::refusal();
        }

        // 満室チェック。既に入っている本人の再入室は数えない。
        $liveCount = $call->liveParticipants()
            ->where('user_id', '!=', $request->user()->id)
            ->count();

        if ($liveCount >= (int) config('webrtc.max_participants')) {
            return response()->json(['message' => 'この通話は満室です。'], 409);
        }

        $participant->update([
            'state' => 'joined',
            'joined_at' => $participant->joined_at ?? now(),
            'left_at' => null,
            'last_seen_at' => now(),
        ]);

        if ($call->status === 'scheduled') {
            $call->update(['status' => 'live', 'started_at' => now()]);
        }

        return $this->roomState($request, $call, 0);
    }

    /**
     * 通話中のポーリング先。名簿の更新と自分宛シグナルの取得を 1 往復にまとめてある。
     * 毎秒叩かれるので、ここだけは問い合わせを増やさないこと。
     */
    public function heartbeatCall(Request $request, Call $call)
    {
        $participant = $this->assertParticipant($request, $call);

        // デモだけ（本番では設定を見るだけで、問い合わせは増えない）。
        if (! DemoMeetingGuard::allows($call, $request)) {
            return DemoMeetingGuard::refusal();
        }

        $validated = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
        ]);

        // 生存報告。これが途切れた参加者は他の人の画面から自動的に消える。
        $participant->forceFill(['last_seen_at' => now()])->save();

        return $this->roomState($request, $call, (int) ($validated['after'] ?? 0));
    }

    /**
     * 退出。ホストが抜けても通話は残す（他の人が話し続けられる）。
     * 全員抜けたら sweepAbandoned が終了扱いにする。
     */
    public function leaveCall(Request $request, Call $call)
    {
        $participant = $this->assertParticipant($request, $call);

        $participant->update([
            'state' => 'left',
            'left_at' => now(),
        ]);

        if ($call->status === 'live' && $call->liveParticipants()->count() === 0) {
            $call->update(['status' => 'ended', 'ended_at' => now()]);
            $call->signals()->delete();
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * 着信を断る。相手の画面には「応答なし」ではなく明示的に拒否と出る。
     */
    public function declineCall(Request $request, Call $call)
    {
        $participant = $this->assertParticipant($request, $call);

        $participant->update(['state' => 'declined']);

        return response()->json(['status' => 'ok']);
    }

    /**
     * 通話を終了する。ホストだけが全員を切れる。
     */
    public function endCall(Request $request, Call $call)
    {
        $this->assertParticipant($request, $call);

        if ($call->created_by !== $request->user()->id) {
            return response()->json(['message' => '通話を終了できるのは発信者だけです。'], 403);
        }

        $call->update([
            'status' => $call->status === 'scheduled' ? 'cancelled' : 'ended',
            'ended_at' => now(),
        ]);

        $call->participants()
            ->where('state', 'joined')
            ->update(['state' => 'left', 'left_at' => now()]);

        $call->signals()->delete();

        return response()->json(['status' => 'ok']);
    }

    /**
     * もう一度呼び出す（参加者の一覧の「招待」）。まだ入っていない人の画面と端末を鳴らし直す。
     *
     * 着信として鳴らすのは「始まった直後」だけなので、出そびれた人はそのままでは気づけない。
     * 押せるのは、いまミーティングに入っている人だけ。相手は、この置き場所で呼べる人に限る。
     */
    public function ringCall(Request $request, Call $call)
    {
        $me = $this->assertParticipant($request, $call);
        $user = $request->user();

        if ($call->status !== 'live' || $me->state !== 'joined') {
            return response()->json(['message' => 'この通話は進行中ではありません。'], 409);
        }

        $validated = $request->validate([
            'user_ids' => ['nullable', 'array', 'max:20'],
            'user_ids.*' => ['integer'],
        ]);

        $channel = $call->channel();
        $memberIds = $channel->callMembers()->pluck('id')->all();
        $wanted = isset($validated['user_ids'])
            ? array_values(array_intersect(array_map('intval', $validated['user_ids']), $memberIds))
            : null;

        $participants = $call->participants()->get()->keyBy('user_id');
        $max = (int) config('webrtc.max_participants');
        $stale = now()->subSeconds(Call::STALE_AFTER_SECONDS);
        $rung = [];

        // 名指しされた人のうち、まだ参加者の行が無い人（後から担当になった人など）は、枠があれば足す。
        foreach ($wanted ?? [] as $id) {
            if ($id === $user->id || $participants->has($id)) {
                continue;
            }
            if ($participants->whereNull('removed_at')->count() >= $max) {
                break;
            }
            $participants->put($id, $call->participants()->create(['user_id' => $id, 'state' => 'invited']));
        }

        foreach ($participants as $id => $p) {
            /** @var CallParticipant $p */
            if ($id === $user->id || $p->removed_at !== null || ! in_array($id, $memberIds, true)) {
                continue;
            }
            if ($wanted !== null && ! in_array($id, $wanted, true)) {
                continue;
            }
            // いま入っている人は鳴らさない。
            if ($p->state === 'joined' && $p->last_seen_at && $p->last_seen_at->gt($stale)) {
                continue;
            }

            $p->update(['state' => 'invited', 'left_at' => null, 'rung_at' => now()]);
            $rung[] = $id;

            // デモでは端末を鳴らさない（作成のときと同じ理由）。画面の着信は、同じネットワークにだけ出る。
            if (! DemoMeetingGuard::enabled()) {
                app(PushNotifier::class)->send($id, 'call_incoming', $this->pushData($call, $channel, $user));
            }
        }

        return response()->json(['rung' => count($rung), 'user_ids' => $rung]);
    }

    /**
     * 参加者をミーティングから外す（ホストだけ）。外された人は、このミーティングには入り直せない。
     * 相手のブラウザは次の heartbeat で 403 を受け取り、自分で接続を畳む。
     */
    public function removeParticipant(Request $request, Call $call, User $user)
    {
        $this->assertParticipant($request, $call);

        if ($call->created_by !== $request->user()->id) {
            return response()->json(['message' => '参加者を外せるのはホストだけです。'], 403);
        }
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => '自分は外せません。'], 422);
        }

        $participant = $call->participants()->where('user_id', $user->id)->first();
        abort_if(! $participant, 404);

        $participant->update([
            'state' => 'left',
            'left_at' => now(),
            'removed_at' => $participant->removed_at ?? now(),
        ]);

        return response()->json(['status' => 'ok']);
    }

    // ------------------------------------------------------------------

    /**
     * 部屋を作る。置き場所（プロジェクトか「なんでも相談」）が違っても、ここから先は同じ。
     */
    private function create(Request $request, MessageChannel $channel)
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'scheduled_at' => ['nullable', 'date'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $user = $request->user();

        // 利用を止めた顧客の「相談」は、記録として読めるだけ（メッセージと同じ）。
        if (! $channel->canPost($user)) {
            return response()->json(['message' => 'This conversation is closed.'], 422);
        }

        $isInstant = empty($validated['scheduled_at']);

        /*
         * 即時呼び出しは、同じ置き場所に部屋を乱立させない。
         * 進行中のミーティングに自分が呼ばれていれば、それを返す（発信ボタンの二度押しと、
         * 相手と同時に「開始」を押したときの対策。2 つの部屋で互いに鳴らし合わないように）。
         */
        if ($isInstant) {
            Call::sweepAbandoned();

            $existing = $channel->calls()
                ->where('status', 'live')
                ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id)->whereNull('removed_at'))
                ->latest('id')
                ->first();

            if ($existing) {
                $existing->load(['creator', 'participants.user', 'project', 'dmUser']);

                return new CallResource($existing);
            }
        }

        $invitable = $this->invitableUsers($channel);

        // 招待先が未指定なら、この置き場所に関われる全員を呼ぶ。
        $invitedIds = isset($validated['user_ids'])
            ? array_values(array_intersect($validated['user_ids'], $invitable->pluck('id')->all()))
            : $invitable->pluck('id')->all();

        // 発信者は必ず参加者に含める。
        $invitedIds = array_values(array_unique(array_merge([$user->id], $invitedIds)));

        $max = (int) config('webrtc.max_participants');
        if (count($invitedIds) > $max) {
            throw ValidationException::withMessages([
                'user_ids' => ["この通話に参加できるのは {$max} 人までです。"],
            ]);
        }

        $call = DB::transaction(function () use ($channel, $user, $validated, $isInstant, $invitedIds) {
            $call = Call::create($channel->attributes() + [
                'created_by' => $user->id,
                'title' => $validated['title'] ?? null,
                'scheduled_at' => $validated['scheduled_at'] ?? null,
                // 即時呼び出しは作った時点で「鳴っている」状態にする。
                'status' => $isInstant ? 'live' : 'scheduled',
                'started_at' => $isInstant ? now() : null,
            ]);

            foreach ($invitedIds as $id) {
                $call->participants()->create([
                    'user_id' => $id,
                    'state' => 'invited',
                ]);
            }

            /*
             * やり取りの中に目印を 1 つ残す（kind=call）。「参加」のボタンと、終わった後の記録になる。
             * 状態（進行中・終了・何分）は読むたびに calls から引くので、ここには番号だけを持つ。
             * 未読の数には数えない（知らせるのは着信とお知らせの役目）。
             */
            Message::create($channel->attributes() + [
                'user_id' => $user->id,
                'kind' => 'call',
                'body' => '',
                'meta' => ['call_id' => $call->id],
            ]);

            return $call;
        });

        // デモだけ: この部屋を、作った人のネットワークに結び付ける（§32-9）。
        DemoMeetingGuard::claim($call, $request);

        $others = array_values(array_filter($invitedIds, fn ($id) => $id !== $user->id));

        /*
         * 即時呼び出しはベルに残さず（画面を開いていれば着信トーストが出る）、
         * スマホへの通知だけ送る。アプリを閉じていても鳴るように。
         * デモでは送らない（相手の端末が同じネットワークにいるかを確かめられないため）。
         */
        if ($isInstant && ! DemoMeetingGuard::enabled()) {
            foreach ($others as $id) {
                app(PushNotifier::class)->send($id, 'call_incoming', $this->pushData($call, $channel, $user));
            }
        }

        // 予約はベルの通知に載せる（即時呼び出しは着信トーストが出るので載せない）。
        if (! $isInstant) {
            foreach ($others as $id) {
                Notification::create([
                    'user_id' => $id,
                    'type' => 'call_scheduled',
                    'data' => $this->pushData($call, $channel, $user) + [
                        'scheduled_at' => $call->scheduled_at?->toIso8601String(),
                    ],
                ]);
            }
        }

        $this->pruneOldSignals();

        $call->load(['creator', 'participants.user', 'project', 'dmUser']);

        return new CallResource($call);
    }

    /** 着信・予約のお知らせに入れる中身。行き先と文面は PushNotifier と画面の notifications.js が決める。 */
    private function pushData(Call $call, MessageChannel $channel, User $host): array
    {
        return [
            'call_id' => $call->id,
            'host_name' => $host->name,
        ] + ($channel->isDm()
            ? ['dm_user_id' => $channel->dmUser->id]
            : ['project_id' => $channel->project->id, 'project_title' => $channel->project->title]);
    }

    private function invitableUsers(MessageChannel $channel)
    {
        // Project::members() と同じ基準（利用を止めた担当者は呼べない）。
        return $channel->callMembers()->orderBy('name')->get();
    }

    private function dmChannel(Request $request, User $user): MessageChannel
    {
        $channel = MessageChannel::forDm($user);
        // 見られない相手のときは、その人がいるかどうかも分からないように 404 にする（メッセージと同じ）。
        abort_unless($channel->canView($request->user()), 404);

        return $channel;
    }

    /**
     * 名簿と自分宛のシグナルをまとめて返す。join / heartbeat の共通の戻り値。
     */
    private function roomState(Request $request, Call $call, int $after)
    {
        $userId = $request->user()->id;

        /*
         * 1 回で持ち出す件数の上限。
         *
         * 書き込み側で 1 件あたりのサイズを縛っているので、ここは
         * 「最悪でも 50 × 64KB」を保証するための二重の歯止め。取りこぼしても
         * $after は進むので次の周期で続きが届く。4 人メッシュの ICE 集中時でも
         * 50 で足り、1対1なら 20 前後しか出ない。
         */
        $signals = $call->signals()
            ->select('id', 'from_user_id', 'type', 'payload')
            ->where('to_user_id', $userId)
            ->when($after > 0, fn ($q) => $q->where('id', '>', $after))
            ->orderBy('id')
            ->limit(50)
            ->get();

        $call->load(['participants.user']);

        return response()->json([
            // toArray() ではなく resolve() を通すこと。生の toArray() だと未ロードの
            // リレーションが MissingValue のまま配列に残り、JSON 化で落ちる。
            'call' => (new CallResource($call))->resolve($request),
            'participants' => CallParticipantResource::collection(
                $call->participants->load('user')
            )->resolve($request),
            'signals' => $signals->map(fn (CallSignal $s) => [
                'id' => $s->id,
                'from_user_id' => $s->from_user_id,
                'type' => $s->type,
                // payload は JSON 文字列で保存してあるので、そのまま復元して返す。
                'payload' => json_decode($s->payload, true),
            ])->all(),
            'last_signal_id' => $signals->max('id') ?? $after,
            'poll_interval_ms' => (int) config('webrtc.poll_interval_ms'),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    private function assertParticipant(Request $request, Call $call)
    {
        $participant = $call->participants()
            ->where('user_id', $request->user()->id)
            ->first();

        abort_if(! $participant, 403, 'この通話には参加できません。');

        // ホストに外された人。画面が理由を出せるように、目印を付けて断る。
        if ($participant->removed_at !== null) {
            abort(response()->json(['message' => 'この通話から外されました。', 'removed' => true], 403));
        }

        return $participant;
    }

    /**
     * 置き場所そのものを見られるか（顧客は自社のプロジェクトと自分の「相談」だけ）。
     * /calls/{call}/… は project.access を通らないので、部屋に入る所（show・join）でここを通す。
     * 会社を外れた人が、残っている参加者の行だけで入れないように。
     */
    private function assertChannelVisible(Request $request, Call $call): void
    {
        abort_unless($call->channel()->canView($request->user()), 403, 'この通話には参加できません。');
    }

    /**
     * 終わった通話のシグナルは意味を持たない。溜まると共有ホスティングの容量を
     * 無駄に食うので、通話を作るたびに古いものを落としておく。
     */
    private function pruneOldSignals(): void
    {
        CallSignal::where('created_at', '<', now()->subHours(6))->delete();
    }
}
