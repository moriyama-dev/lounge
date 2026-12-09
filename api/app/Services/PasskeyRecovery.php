<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\PasskeyLink;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * パスキー追加リンク（復旧）の発行と使用。管理画面と artisan コマンドの両方から同じ処理を呼ぶ。
 */
class PasskeyRecovery
{
    public function __construct(private Passkeys $passkeys) {}

    /**
     * リンクを発行する。$revokeExisting なら、発行した時点で今のパスキーとログイン中のセッションを
     * すべて消す（紛失・盗難のとき。リンクが使われるのを待たずに、なくした端末を締め出す）。
     *
     * @return array{0: PasskeyLink, 1: string}
     */
    public function issue(User $user, ?int $createdBy, int $minutes, bool $revokeExisting): array
    {
        return DB::transaction(function () use ($user, $createdBy, $minutes, $revokeExisting) {
            if ($revokeExisting) {
                $user->passkeys()->delete();
                $user->tokens()->delete();
            }

            return PasskeyLink::issue($user, $createdBy, $minutes, $revokeExisting);
        });
    }

    /**
     * リンクでパスキーを足す。一度きりの判定は条件付き UPDATE で行い、同時に2回押されても
     * 足されるのは1つだけ。使われたら知らせる（本人の知らない追加に気づけるように）。
     * 本人が自分で発行したリンク（パスキー画面の「別の端末を追加」）は、ふつうの追加と同じく
     * 本人と developer に知らせる。developer が発行した復旧のリンクは developer に知らせる。
     *
     * @return User|null 使用済み・期限切れになっていたら null
     *
     * @throws PasskeyException
     */
    public function redeem(PasskeyLink $link, string $ceremony, array $credential, ?string $userAgent): ?User
    {
        $record = $this->passkeys->verifyLinkRegistration($link, $ceremony, $credential);

        $passkey = null;
        $user = DB::transaction(function () use ($link, $record, $userAgent, &$passkey) {
            $claimed = PasskeyLink::whereKey($link->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->update(['used_at' => now()]);

            if ($claimed !== 1) {
                return null;
            }

            $passkey = $this->passkeys->savePasskey($link->user, $record, Passkeys::guessDeviceName($userAgent));

            return $link->user;
        });

        if ($user && $link->isSelfIssued()) {
            $this->passkeys->notifyAdded($user, $passkey);
        } elseif ($user) {
            $this->notifyDevelopers($link, $user);
        }

        return $user;
    }

    private function notifyDevelopers(PasskeyLink $link, User $user): void
    {
        foreach (User::where('role', 'developer')->pluck('id') as $developerId) {
            Notification::create([
                'user_id' => $developerId,
                'type' => 'passkey_link_used',
                'data' => [
                    'actor_name' => $user->name,
                    'email' => $user->email,
                    'client_id' => $user->role === 'client' ? $user->id : null,
                    'revoked_existing' => $link->revoked_existing,
                ],
            ]);
        }
    }
}
