<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'avatar_path',
        'notification_preferences',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'webauthn_id',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'notification_preferences' => 'array',
            'deactivated_at' => 'datetime',
        ];
    }

    /** 利用を止めた担当者（交代・退職）。行と記録は残るが、ログインもお知らせも止まる（App\Services\ClientAccess）。 */
    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function scopeActive($query)
    {
        return $query->whereNull('deactivated_at');
    }

    /**
     * 端末への通知（Web Push）を分類ごとにオン・オフできる。
     * ベルのお知らせ一覧はこの設定に関係なく残る（記録なので）。
     */
    public const NOTIFICATION_CATEGORIES = ['message', 'task', 'request', 'invoice', 'call', 'subscription'];

    /** 保存値に無い分類はオン。古い行（null）も全部オンになる。 */
    public function notificationPreferences(): array
    {
        $saved = $this->notification_preferences ?? [];

        return collect(self::NOTIFICATION_CATEGORIES)
            ->mapWithKeys(fn ($c) => [$c => (bool) ($saved[$c] ?? true)])
            ->all();
    }

    public function wantsPush(string $category): bool
    {
        return $this->notificationPreferences()[$category] ?? true;
    }

    // role enum values: developer, client

    protected static function booted(): void
    {
        // Sanctum のトークンは多態関連で外部キーが無いので、削除時に明示的に破棄する。
        static::deleting(fn (User $user) => $user->tokens()->delete());
    }

    public function companies()
    {
        return $this->belongsToMany(Company::class)->withPivot('is_primary')->withTimestamps();
    }

    public function projects()
    {
        return $this->hasManyThrough(Project::class, Company::class);
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    public function pushSubscriptions()
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function passkeys()
    {
        return $this->hasMany(Passkey::class);
    }
}
