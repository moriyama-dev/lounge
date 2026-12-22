<?php

namespace App\Services;

use App\Models\Call;
use App\Models\Message;
use App\Models\MessageRead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * メッセージの置き場所（§31）。
 *   - project: プロジェクトのやり取り。その会社の担当者全員と developer が見る。
 *   - dm:      「なんでも相談」。顧客 1 人と developer の 1 対 1。同じ会社のほかの担当者には見えない。
 *
 * 「誰が見られるか・書けるか・誰に知らせるか・どこまで読んだか」をここに集める。
 * コントローラで同じ判定を書き分けないこと（片方だけ直す事故を防ぐ）。
 */
final class MessageChannel
{
    private function __construct(
        public readonly string $kind,
        public readonly ?Project $project = null,
        public readonly ?User $dmUser = null,
    ) {}

    public static function forProject(Project $project): self
    {
        return new self('project', project: $project);
    }

    /** $client ＝「なんでも相談」の相手の顧客。 */
    public static function forDm(User $client): self
    {
        return new self('dm', dmUser: $client);
    }

    public static function fromMessage(Message $message): self
    {
        return $message->dm_user_id
            ? self::forDm($message->dmUser)
            : self::forProject($message->project);
    }

    public function isDm(): bool
    {
        return $this->kind === 'dm';
    }

    public function id(): int
    {
        return $this->isDm() ? $this->dmUser->id : $this->project->id;
    }

    /** 'project:12' / 'dm:5' */
    public function key(): string
    {
        return $this->kind.':'.$this->id();
    }

    /** 新しいメッセージに入れる列。 */
    public function attributes(): array
    {
        return $this->isDm()
            ? ['project_id' => null, 'dm_user_id' => $this->dmUser->id]
            : ['project_id' => $this->project->id, 'dm_user_id' => null];
    }

    /** この置き場所のメッセージ（返信も含む）。 */
    public function messages(): Builder
    {
        return $this->isDm()
            ? Message::query()->where('dm_user_id', $this->dmUser->id)
            : Message::query()->where('project_id', $this->project->id);
    }

    /** この置き場所のミーティング（§32）。 */
    public function calls(): Builder
    {
        return $this->isDm()
            ? Call::query()->where('dm_user_id', $this->dmUser->id)
            : Call::query()->where('project_id', $this->project->id);
    }

    /**
     * ミーティングに呼べる人（利用を止めた人は呼べない）。
     * プロジェクト：その会社の担当者全員と developer。「なんでも相談」：その顧客と developer。
     */
    public function callMembers(): Builder
    {
        if ($this->isDm()) {
            return User::query()->active()->where(fn ($q) => $q
                ->where('role', 'developer')
                ->orWhere('id', $this->dmUser->id));
        }

        return $this->project->members();
    }

    public function canView(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->isDm()) {
            // 相手は顧客だけ。developer どうしや developer 自身の「相談」は作らない。
            if ($this->dmUser->role !== 'client') {
                return false;
            }

            return $user->role === 'developer' || $user->id === $this->dmUser->id;
        }

        return $user->role === 'developer'
            || $user->companies()->whereKey($this->project->company_id)->exists();
    }

    /** 書けるか。利用を止めた顧客（交代・退職）の「相談」は、記録として読めるが書き足せない。 */
    public function canPost(User $user): bool
    {
        if (! $this->canView($user)) {
            return false;
        }

        return ! ($this->isDm() && $this->dmUser->isDeactivated());
    }

    /**
     * 新しいメッセージを知らせる相手（送った本人は除く）。利用を止めた人には Notification 側でも作らない。
     *
     * @return Collection<int, int>
     */
    public function recipientIds(User $sender): Collection
    {
        if ($this->isDm()) {
            $ids = $sender->id === $this->dmUser->id
                ? User::query()->active()->where('role', 'developer')->pluck('id')
                : collect([$this->dmUser->id]);

            return $ids->reject(fn ($id) => $id === $sender->id)->values();
        }

        return $this->project->members()->whereKeyNot($sender->id)->pluck('id');
    }

    public function lastReadId(User $user): int
    {
        return (int) MessageRead::where('user_id', $user->id)
            ->where('channel', $this->key())
            ->value('last_read_message_id');
    }

    /** いま見えている一番新しいメッセージまで読んだことにする。 */
    public function markRead(User $user): void
    {
        $latest = (int) $this->messages()->max('id');
        if ($latest === 0 || $latest <= $this->lastReadId($user)) {
            return;
        }

        MessageRead::updateOrCreate(
            ['user_id' => $user->id, 'channel' => $this->key()],
            ['last_read_message_id' => $latest],
        );
    }

    /** 自分以外が書いた、まだ読んでいないメッセージの数。 */
    public function unreadCount(User $user): int
    {
        return $this->messages()
            ->where('id', '>', $this->lastReadId($user))
            ->where('user_id', '!=', $user->id)
            ->where('kind', 'text')
            ->count();
    }

    /** お知らせ（ベル）のうち、この置き場所のメッセージのものを既読にする。 */
    public function markNotificationsRead(User $user): void
    {
        $query = $user->notifications()->whereNull('read_at');

        $this->isDm()
            ? $query->where('type', 'dm_received')->where('data->dm_user_id', $this->dmUser->id)
            : $query->where('type', 'message_received')->where('data->project_id', $this->project->id);

        $query->update(['read_at' => now()]);
    }
}
