<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CallResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'dm_user_id' => $this->dm_user_id,
            /*
             * 置き場所（メッセージの一覧の行と同じ形）。title はプロジェクト名か、
             * 「なんでも相談」の相手の顧客の名前（読み込んであるときだけ）。
             * 顧客の画面は、自分の相談を「Takumi Web Services」の名前で出す（画面側で決める）。
             */
            'channel' => [
                'kind' => $this->dm_user_id ? 'dm' : 'project',
                'id' => $this->dm_user_id ?? $this->project_id,
                'title' => $this->dm_user_id
                    ? ($this->relationLoaded('dmUser') ? $this->dmUser?->name : null)
                    : ($this->relationLoaded('project') ? $this->project?->title : null),
            ],
            'title' => $this->title,
            'scheduled_at' => $this->scheduled_at,
            'status' => $this->status,
            'started_at' => $this->started_at,
            'ended_at' => $this->ended_at,
            'created_at' => $this->created_at,
            'created_by' => $this->created_by,
            'is_host' => $request->user()?->id === $this->created_by,
            'creator' => new UserResource($this->whenLoaded('creator')),
            'participants' => CallParticipantResource::collection($this->whenLoaded('participants')),
            'project' => new ProjectResource($this->whenLoaded('project')),
        ];
    }
}
