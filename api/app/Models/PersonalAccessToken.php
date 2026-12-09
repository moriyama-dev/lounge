<?php

namespace App\Models;

use App\Services\TestLogin;
use App\Services\ViewAs;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * ログイン状態を「使うたびに延びる」形にする（/home/yoshi/CLAUDE.md のログイン仕様）。
 *
 * - 発行時に、使われないまま切れる期限（idle_days 後）を付ける。
 * - 使われるたびに Sanctum が last_used_at を書くので、同じ保存で期限も先へ送る
 *   （書き込みは今と同じ1回のまま）。期限切れのトークンは Sanctum がその前に断るので、
 *   切れたものが生き返ることはない。
 * - それとは別に、発行からの上限（config sanctum.expiration）で、いつかは必ず入り直してもらう。
 */
class PersonalAccessToken extends SanctumToken
{
    /** 最後に本人確認した時刻（App\Services\RecentAuth）。Sanctum の $casts に足す。 */
    protected function casts(): array
    {
        return ['reauthenticated_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $token) {
            $token->expires_at ??= self::idleDeadline();
        });

        // 「この顧客として見る」（ViewAs）と確認用アカウント（TestLogin）のトークンは、発行時の短い期限のまま延ばさない。
        static::updating(function (self $token) {
            if ($token->isDirty('last_used_at') && $token->expires_at !== null
                && ! in_array($token->name, [ViewAs::TOKEN_NAME, TestLogin::TOKEN_NAME], true)) {
                $token->expires_at = self::idleDeadline();
            }
        });
    }

    public static function idleDeadline(): \DateTimeInterface
    {
        return now()->addDays((int) config('sanctum.idle_days', 30));
    }
}
