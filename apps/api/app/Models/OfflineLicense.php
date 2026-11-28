<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OfflineLicense extends Model
{
    public const CHECK_CONSTRAINTS = [
        'offline_licenses_period_valid' => 'expires_at > issued_at',
        'offline_licenses_revocation_consistent' => '(revoked_at is null) = (revoke_reason is null)',
    ];

    protected $guarded = ['*'];

    protected $casts = [
        'issued_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(OfflineDevice::class, 'offline_device_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function displayCode(): string
    {
        return implode('-', str_split((string) $this->mark_code, 4));
    }
}
