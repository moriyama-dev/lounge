<?php

namespace App\Http\Resources;

use App\Models\Call;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user();
        $window = (int) config('messages.edit_window_hours');

        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'dm_user_id' => $this->dm_user_id,
            'parent_id' => $this->parent_id,
            'kind' => $this->kind ?? 'text',
            'body' => $this->body,
            // kind=moved のときだけ（移した先のプロジェクト）。
            'meta' => $this->kind === 'moved' ? $this->meta : null,
            // kind=call のときだけ（ミーティングの目印。§32）。状態は読むたびに calls から引く。
            'call' => $this->kind === 'call' ? $this->callSummary($me) : null,
            'created_at' => $this->created_at,
            'edited_at' => $this->edited_at,
            'can_edit' => $me !== null
                && $this->user_id === $me->id
                && ($this->kind ?? 'text') === 'text'
                && $this->created_at?->gt(now()->subHours($window)),
            'user' => new UserResource($this->whenLoaded('user')),
            'attachments' => $this->whenLoaded('attachments', fn () => $this->attachments->map(fn ($a) => [
                'id' => $a->id,
                'filename' => $a->filename,
                'size' => $a->size,
                'mime_type' => $a->mime_type,
                'is_image' => $a->isImage(),
            ])->values()),
            'reactions' => $this->whenLoaded('reactions', fn () => $this->reactions
                ->groupBy('emoji')
                ->map(fn ($group, $key) => [
                    'key' => $key,
                    'emoji' => config("messages.reactions.$key", $key),
                    'count' => $group->count(),
                    'mine' => $me !== null && $group->contains('user_id', $me->id),
                    'names' => $group->map(fn ($r) => $r->user?->name)->filter()->values(),
                ])
                ->sortBy(fn ($r) => array_search($r['key'], array_keys(config('messages.reactions')), true))
                ->values()),
            'replies' => MessageResource::collection($this->whenLoaded('replies')),
        ];
    }

    /**
     * ミーティングの目印に付ける中身。MessageController が call を読み込んで渡す（1 通ずつ引かないように）。
     * 読み込まれていないとき（投稿の直後など）は、ここで引く。
     */
    private function callSummary(?User $me): ?array
    {
        $call = $this->resource->relationLoaded('call')
            ? $this->resource->getRelation('call')
            : Call::with('participants')->find((int) ($this->meta['call_id'] ?? 0));

        if (! $call) {
            return null;
        }

        $mine = $me ? $call->participants->firstWhere('user_id', $me->id) : null;

        return [
            'id' => $call->id,
            'title' => $call->title,
            'status' => $call->status,
            'scheduled_at' => $call->scheduled_at,
            'started_at' => $call->started_at,
            'ended_at' => $call->ended_at,
            'is_host' => $me !== null && $me->id === $call->created_by,
            // 始めた人のほかに、誰かが入ったか（誰も出なかった呼び出しを「応答なし」と出すため）。
            'answered' => $call->participants->whereNotNull('joined_at')->count() >= 2,
            // 自分が呼ばれていて、まだ入れるか（「参加」のボタンを出すか）。
            'can_join' => $mine !== null
                && $mine->removed_at === null
                && in_array($call->status, ['live', 'scheduled'], true),
        ];
    }
}
