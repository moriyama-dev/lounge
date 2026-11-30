<?php

namespace App\Services;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * 「この顧客として見る」（/home/yoshi/CLAUDE.md のログイン仕様「Shadow ユーザー」）。
 *
 * ログイン中の developer が、顧客と全く同じ画面を閲覧専用で見るための短い期限のトークン。
 * トークンは developer の行に発行し（誰が見たかが残る）、能力（abilities）に
 * 「どの顧客として」と「どのログインから出したか」を書く。リクエストごとの差し替えと
 * 閲覧専用の扱いは ViewAsClient ミドルウェア。
 *
 * - 期限は発行から HOURS 時間で、使っても延びない（PersonalAccessToken 参照）。
 * - 出した元の developer のログインが終わる（ログアウト・取り消し・期限切れ）と一緒に使えなくなる。
 */
class ViewAs
{
    public const TOKEN_NAME = 'view-as';

    public const HOURS = 2;

    /** @return array{token: string, expires_at: \DateTimeInterface} */
    public static function issue(User $developer, PersonalAccessToken $from, User $client): array
    {
        $expiresAt = now()->addHours(self::HOURS);
        $token = $developer->createToken(
            self::TOKEN_NAME,
            ['view-as:'.$client->id, 'from:'.$from->getKey()],
            $expiresAt,
        );

        Log::info('view-as started', ['developer_id' => $developer->id, 'client_id' => $client->id]);

        return ['token' => $token->plainTextToken, 'expires_at' => $expiresAt];
    }

    public static function isViewAsToken(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken && $token->name === self::TOKEN_NAME;
    }

    /**
     * このトークンで見る顧客。トークンの持ち主がもう developer でない、顧客が消えた・
     * client でなくなった、出した元のログインが終わっている、のどれかなら null。
     */
    public static function clientFor(PersonalAccessToken $token): ?User
    {
        $viewer = $token->tokenable;
        if (! $viewer instanceof User || $viewer->role !== 'developer') {
            return null;
        }

        $clientId = self::abilityValue($token, 'view-as');
        $fromId = self::abilityValue($token, 'from');
        if (! $clientId || ! $fromId) {
            return null;
        }

        $fromAlive = PersonalAccessToken::whereKey($fromId)
            ->where('tokenable_type', $viewer->getMorphClass())
            ->where('tokenable_id', $viewer->getKey())
            ->where('name', '!=', self::TOKEN_NAME)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
        if (! $fromAlive) {
            return null;
        }

        $client = User::find($clientId);

        return $client?->role === 'client' ? $client : null;
    }

    private static function abilityValue(PersonalAccessToken $token, string $key): ?int
    {
        foreach ((array) $token->abilities as $ability) {
            if (preg_match('/^'.$key.':(\d+)$/', (string) $ability, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }
}
