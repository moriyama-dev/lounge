<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * どこまで読んだか（人 × 置き場所ごとに 1 行）。channel は 'project:<id>' または 'dm:<顧客の id>'。
 * 未読の数と、画面の「ここから新しいメッセージ」の線に使う。
 */
class MessageRead extends Model
{
    protected $fillable = ['user_id', 'channel', 'last_read_message_id'];
}
