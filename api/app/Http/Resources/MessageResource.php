<?php

namespace App\Http\Resources;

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
}
