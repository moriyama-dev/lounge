<?php

namespace App\Services;

use App\Models\User;

/**
 * SNS Service（別のアプリ。顧客向けの SNS コンテンツ生成）への入口。
 *
 * SNS Service は自前のログインを持たず、Lounge にログインした人が、Lounge の中のボタンから
 * 来たときだけ入れる。そのために Lounge が「署名付きの入場券」を作り、SNS Service が確かめる。
 * 入場券は 60 秒で切れ、一度しか使えない（使用済みの番号は SNS Service 側が覚えている）。
 *
 * 形:  base64url(JSON) . "." . base64url(HMAC-SHA256(base64url(JSON), 共有の秘密))
 *
 * 共有の秘密（services.sns_service.secret）が無い環境では無効で、ボタンも出さない。
 * デモは資格情報を公開しているので、デモの .env には入れないこと（誰でも入れてしまう）。
 */
class SnsServiceLaunch
{
    /** 入場券の有効期間（秒）。ボタンを押してから移動するまでの間だけ使えればよい。 */
    private const TTL = 60;

    /** 秘密が短いと総当たりできてしまうので、これより短い値では有効にしない。 */
    private const MIN_SECRET_LENGTH = 32;

    public static function enabled(): bool
    {
        return filled(config('services.sns_service.url'))
            && strlen((string) config('services.sns_service.secret')) >= self::MIN_SECRET_LENGTH;
    }

    /** この利用者として SNS Service に入るための URL。呼ぶたびに新しい入場券になる。 */
    public static function urlFor(User $user, ?string $locale = null): string
    {
        // SNS Service 側は会社を 1 つの契約として扱う（同じ会社の人はデータを共有する）。
        // 複数の会社に属する人は、番号の一番若い会社で入る。
        $company = $user->companies()->orderBy('companies.id')->first();
        $now = now()->timestamp;

        $body = self::base64Url(json_encode([
            'iss' => 'lounge',
            'aud' => 'sns-service',
            'iat' => $now,
            'exp' => $now + self::TTL,
            'jti' => bin2hex(random_bytes(16)),
            'sub' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'locale' => in_array($locale, ['ja', 'en'], true) ? $locale : null,
            'company_id' => $company?->id,
            'company_name' => $company?->name,
            'timezone' => $company?->timezone,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $signature = self::base64Url(
            hash_hmac('sha256', $body, (string) config('services.sns_service.secret'), true)
        );

        return rtrim((string) config('services.sns_service.url'), '/').'/sso?token='.$body.'.'.$signature;
    }

    private static function base64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
