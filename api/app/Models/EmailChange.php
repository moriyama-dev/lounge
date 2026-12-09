<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * ログイン用メールアドレスの変更の確認待ち（/var/www/CLAUDE.md §21）。
 *
 * 2 つで確かめる:
 * - リンク … 新しいアドレスにだけ届く（そのアドレスを受け取れる人か）。トークンはハッシュで持つ。
 * - 6 桁のコード … 変更を頼んだ本人の画面（パスキーの設定画面）にだけ出る（頼んだ本人か）。
 *   画面を開き直しても出せるように、APP_KEY で暗号化して持つ。
 * リンクを開いてコードを入れると切り替わる。コードを MAX_ATTEMPTS 回まちがえるとリンクごと使えなくなる。
 */
class EmailChange extends Model
{
    public const TTL_MINUTES = 30;

    public const MAX_ATTEMPTS = 5;

    protected $fillable = ['user_id', 'new_email', 'token_hash', 'code', 'attempts', 'locale', 'expires_at', 'used_at'];

    protected $hidden = ['token_hash', 'code'];

    protected function casts(): array
    {
        return [
            'code' => 'encrypted',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * 確認待ちを作り、平文のトークンとコードを返す。同じ人のほかの確認待ちは消す（常に 1 つだけ）。
     *
     * @return array{0: self, 1: string, 2: string}
     */
    public static function issue(User $user, string $newEmail, string $locale): array
    {
        $token = Str::random(64);
        $code = sprintf('%06d', random_int(0, 999999));

        self::where('user_id', $user->id)->whereNull('used_at')->delete();

        $change = self::create([
            'user_id' => $user->id,
            'new_email' => $newEmail,
            'token_hash' => self::hashToken($token),
            'code' => $code,
            'locale' => $locale,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        return [$change, $token, $code];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        return self::with('user')->where('token_hash', self::hashToken($token))->first();
    }

    public static function url(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/email-change/'.$token;
    }

    /** 画面に出す形（「123 456」）。 */
    public static function format(string $code): string
    {
        return substr($code, 0, 3).' '.substr($code, 3);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isLocked(): bool
    {
        return $this->attempts >= self::MAX_ATTEMPTS;
    }

    public function attemptsLeft(): int
    {
        return max(0, self::MAX_ATTEMPTS - $this->attempts);
    }
}
