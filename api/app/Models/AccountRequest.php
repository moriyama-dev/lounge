<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ログイン画面からの受付（「ログインできない」の連絡・パスワードの再設定）。
 * 送信は App\Console\Commands\ProcessAccountRequests（毎分）。
 */
class AccountRequest extends Model
{
    public const LOGIN_HELP = 'login_help';

    public const PASSWORD_RESET = 'password_reset';

    /** 同じ人の「ログインできない」は、この間に 1 回だけ受け付ける（developer と本人の受信箱を埋めないため）。 */
    public const LOGIN_HELP_COOLDOWN_MINUTES = 60;

    protected $fillable = ['user_id', 'kind', 'locale', 'processed_at'];

    protected $casts = ['processed_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
