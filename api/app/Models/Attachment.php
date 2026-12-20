<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * 添付ファイル。今はメッセージにだけ付く（§31）。ファイルは公開されない場所（disk 'local'＝storage/app/private）に置き、
 * 見られる人だけが GET /attachments/{id} で受け取る。
 */
class Attachment extends Model
{
    use HasFactory;

    public const DISK = 'local';

    protected $fillable = [
        'attachable_type',
        'attachable_id',
        'filename',
        'path',
        'size',
        'mime_type',
        'uploaded_by',
    ];

    protected static function booted(): void
    {
        static::deleting(function (Attachment $attachment) {
            Storage::disk(self::DISK)->delete($attachment->path);
        });
    }

    public function attachable()
    {
        return $this->morphTo();
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }
}
