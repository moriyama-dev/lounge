<?php

namespace App\Services;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * 「最近ログイン（または本人確認）したか」。
 *
 * ログイン状態は最長 365 日続くので、それを盗まれた（共用端末の放置・不正なスクリプトなど）だけで
 * 自分のパスキーを足されると、トークンが切れても入り続けられてしまう。
 * そこで、パスキーの追加・削除と、顧客へのパスキー追加リンクの発行は、
 * ログインまたは本人確認から WINDOW_MINUTES 分以内に限る（ミドルウェア recent-auth）。
 */
class RecentAuth
{
    public const WINDOW_MINUTES = 10;

    public static function isRecent(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        // DB に無いトークン（テストの Sanctum::actingAs）は対象外。この API はトークンでしか
        // ログインできず、本番で届くのは必ず DB の行なので、ここが本番の抜け道になることはない。
        if (! $token instanceof PersonalAccessToken || ! $token->getKey()) {
            return true;
        }

        $since = now()->subMinutes(self::WINDOW_MINUTES);

        return ($token->created_at && $token->created_at->gt($since))
            || ($token->reauthenticated_at && $token->reauthenticated_at->gt($since));
    }

    /** 本人確認ができた。このログイン状態だけを「最近」にする（ほかの端末のログインは変えない）。 */
    public static function mark(Request $request): void
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken && $token->getKey()) {
            $token->forceFill(['reauthenticated_at' => now()])->save();
        }
    }

    /** 本人確認の方法。パスキーが無い人はログインし直してもらう。 */
    public static function method(User $user): string
    {
        return $user->passkeys()->exists() ? 'passkey' : 'login';
    }
}
