<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** メッセージのリアクション（👍 ✅ 👀）。emoji は config('messages.reactions') のキー。 */
class MessageReaction extends Model
{
    protected $fillable = ['message_id', 'user_id', 'emoji'];

    public function message()
    {
        return $this->belongsTo(Message::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
