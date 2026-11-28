<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WorkDownload extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';

    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected $fillable = [
        'code',
        'user_id',
        'book_id',
        'format',
        'fingerprint',
        'status',
        'path',
        'size',
        'error',
        'download_count',
        'ready_at',
        'expires_at',
        'last_downloaded_at',
    ];

    protected $casts = [
        'size' => 'integer',
        'download_count' => 'integer',
        'ready_at' => 'datetime',
        'expires_at' => 'datetime',
        'last_downloaded_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class)->withTrashed();
    }

    public static function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 12; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (static::where('code', $code)->exists());

        return $code;
    }

    public function displayCode(): string
    {
        return implode('-', str_split($this->code, 4));
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY
            && $this->path
            && $this->expires_at
            && $this->expires_at->isFuture()
            && Storage::disk(config('downloads.disk'))->exists($this->path);
    }

    public function filename(): string
    {
        $base = Str::slug((string) $this->book?->title) ?: 'obra';

        return Str::limit($base, 80, '').'.'.$this->format;
    }

    public function markFailed(string $message): void
    {
        $this->forceFill(['status' => self::STATUS_FAILED, 'error' => Str::limit($message, 250, '')])->save();
    }
}
