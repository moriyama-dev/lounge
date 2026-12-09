<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * パスキー追加リンク。どの端末でも入れなくなった人に送り、既存のアカウントにパスキーを足してもらう。
 * 招待リンクと同じく、リンクそのものが「鍵」なので、トークンはハッシュでしか持たず、短い期限で1回きり。
 */
class PasskeyLink extends Model
{
    /** 管理画面から発行するときの有効期間（時間）。招待と同じく 72 時間以内。 */
    public const TTL_HOURS = 72;

    /**
     * 本人がパスキー画面で、自分の別の端末を足すために発行するときの有効期間（分）。
     * パソコンの画面の QR をその場でスマホで読む使い方なので短くする。
     */
    public const SELF_TTL_MINUTES = 10;

    protected $fillable = ['user_id', 'created_by', 'token_hash', 'revoked_existing', 'expires_at', 'used_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'revoked_existing' => 'boolean',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    /**
     * リンクを作り、平文のトークンを返す（DB には残さないので、画面やコンソールに1回だけ出す）。
     * 同じユーザーの未使用のリンクは消す（使えるリンクは常に1本だけ）。
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(User $user, ?int $createdBy, int $minutes = self::TTL_HOURS * 60, bool $revokedExisting = false): array
    {
        $token = Str::random(64);

        self::where('user_id', $user->id)->whereNull('used_at')->delete();

        $link = self::create([
            'user_id' => $user->id,
            'created_by' => $createdBy,
            'token_hash' => self::hashToken($token),
            'revoked_existing' => $revokedExisting,
            'expires_at' => now()->addMinutes($minutes),
        ]);

        return [$link, $token];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        return self::with('user')->where('token_hash', self::hashToken($token))->first();
    }

    /** 画面に出すリンク。 */
    public static function url(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/passkey-link/'.$token;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /** 本人が自分で発行したリンクか（パスキー画面の「別の端末を追加」）。 */
    public function isSelfIssued(): bool
    {
        return $this->created_by !== null && $this->created_by === $this->user_id;
    }

    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }
}
