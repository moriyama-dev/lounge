<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Invitation extends Model
{
    /** 招待リンクの有効期間（時間）。/home/yoshi/CLAUDE.md のログイン仕様（72 時間以内）。 */
    public const TTL_HOURS = 72;

    protected $fillable = ['company_id', 'created_by', 'email', 'token_hash', 'expires_at', 'accepted_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'accepted_at' => 'datetime',
    ];

    /**
     * 招待を作り、リンク用の平文トークンを返す。平文は DB に残さないので、
     * 呼び出し側はこの戻り値を画面に1回だけ出す。
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(int $companyId, int $createdBy, ?string $email): array
    {
        $token = Str::random(64);

        $invitation = self::create([
            'company_id' => $companyId,
            'created_by' => $createdBy,
            'email' => $email,
            'token_hash' => self::hashToken($token),
            'expires_at' => now()->addHours(self::TTL_HOURS),
        ]);

        return [$invitation, $token];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        return self::with('company')->where('token_hash', self::hashToken($token))->first();
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }
}
