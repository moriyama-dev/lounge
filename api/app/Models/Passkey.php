<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Passkey extends Model
{
    protected $fillable = [
        'user_id',
        'credential_id_hash',
        'credential_id',
        'name',
        'data',
        'backed_up',
        'last_used_at',
    ];

    // 公開鍵とはいえ、画面には要らないので返さない。
    protected $hidden = ['credential_id_hash', 'credential_id', 'data'];

    protected function casts(): array
    {
        return [
            'backed_up' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashId(string $rawCredentialId): string
    {
        return hash('sha256', $rawCredentialId);
    }
}
