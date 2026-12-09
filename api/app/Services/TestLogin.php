<?php

namespace App\Services;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 確認用アカウントでのログイン。
 *
 * developer が「設定」の画面のボタンから、確認用の client（.env の TEST_ACCOUNT_EMAILS）として
 * 新しいタブでログインする。「この顧客として見る」（ViewAs）と違って閲覧専用ではなく、
 * 本人と同じように操作できる。そのため対象は .env に書いた確認用アカウントだけにし、
 * 本物の顧客には使えない。デモでは使えない。
 *
 * 流れ: developer の画面が券を発行（1 分・1 回きり・ハッシュで保存）→ 新しいタブが URL の # で
 * 券を受け取り、ログインのトークンに替える。トークンはそのタブの sessionStorage にだけ置くので、
 * 同じブラウザの developer のログインはそのまま残る。
 */
class TestLogin
{
    public const TOKEN_NAME = 'test-login';

    /** ログインの長さ。使っても延びない（PersonalAccessToken）。 */
    public const HOURS = 12;

    public const TICKET_SECONDS = 60;

    public static function enabled(): bool
    {
        return ! config('demo.enabled') && config('auth.test_accounts') !== [];
    }

    /** @return Collection<int, User> */
    public static function accounts(): Collection
    {
        if (! self::enabled()) {
            return collect();
        }

        return User::where('role', 'client')
            ->whereIn(DB::raw('LOWER(email)'), config('auth.test_accounts'))
            ->orderBy('id')
            ->get();
    }

    public static function isTestAccount(?User $user): bool
    {
        return self::enabled()
            && $user?->role === 'client'
            && in_array(mb_strtolower($user->email), config('auth.test_accounts'), true);
    }

    /** 券を発行する。呼ぶ前に isTestAccount を確かめること。 */
    public static function issueTicket(User $developer, User $account): string
    {
        DB::table('test_login_tickets')->where('expires_at', '<', now())->delete();

        $ticket = Str::random(48);
        DB::table('test_login_tickets')->insert([
            'token_hash' => self::hash($ticket),
            'user_id' => $account->id,
            'developer_id' => $developer->id,
            'expires_at' => now()->addSeconds(self::TICKET_SECONDS),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $ticket;
    }

    /**
     * 券をログインに替える。使えない券（無い・期限切れ・使用済み・対象から外れた）なら null。
     * 同時に 2 回届いても、消せた 1 回だけが通る。
     *
     * @return array{token: string, expires_at: \DateTimeInterface, user: User}|null
     */
    public static function redeem(string $ticket): ?array
    {
        $row = DB::table('test_login_tickets')->where('token_hash', self::hash($ticket))->first();
        if (! $row) {
            return null;
        }

        $taken = DB::table('test_login_tickets')
            ->where('id', $row->id)
            ->where('expires_at', '>', now())
            ->delete();
        if ($taken !== 1) {
            return null;
        }

        $user = User::find($row->user_id);
        if (! self::isTestAccount($user) || User::find($row->developer_id)?->role !== 'developer') {
            return null;
        }

        $expiresAt = now()->addHours(self::HOURS);
        $token = $user->createToken(self::TOKEN_NAME, ['*'], $expiresAt);

        Log::info('test-login started', ['developer_id' => $row->developer_id, 'user_id' => $user->id]);

        return ['token' => $token->plainTextToken, 'expires_at' => $expiresAt, 'user' => $user];
    }

    public static function isTestLoginToken(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken && $token->name === self::TOKEN_NAME;
    }

    private static function hash(string $ticket): string
    {
        return hash('sha256', $ticket);
    }
}
