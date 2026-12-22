<?php

namespace App\Models;

use App\Services\MessageChannel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * メッセージ。置き場所はプロジェクト（project_id）か、「なんでも相談」＝顧客 1 人と developer の
 * 1 対 1（dm_user_id＝その顧客）のどちらか片方（§31）。どこに置かれているかは MessageChannel で扱う。
 *
 * kind: text（ふつうのメッセージ）／ moved（「プロジェクトへ移しました」の目印。meta に移した先）
 *       ／ call（ミーティングの目印。meta に call_id。状態は読むたびに calls から引く。§32）
 */
class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'dm_user_id',
        'parent_id',
        'user_id',
        'kind',
        'body',
        'meta',
        'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'edited_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // 添付の行とファイルも消す（Attachment::deleting がファイルを消す）。
        static::deleting(function (Message $message) {
            $message->attachments()->get()->each->delete();
        });
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function dmUser()
    {
        return $this->belongsTo(User::class, 'dm_user_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function parent()
    {
        return $this->belongsTo(Message::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(Message::class, 'parent_id')->orderBy('created_at')->orderBy('id');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function reactions()
    {
        return $this->hasMany(MessageReaction::class);
    }

    public function channel(): MessageChannel
    {
        return MessageChannel::fromMessage($this);
    }
}
