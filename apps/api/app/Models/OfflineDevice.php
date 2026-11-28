<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OfflineDevice extends Model
{
    public const PLATFORMS = ['ios', 'android'];

    public const CHECK_CONSTRAINTS = [
        'offline_devices_platform_allowed' => "platform in ('ios', 'android')",
        'offline_devices_name_present' => 'char_length(btrim(name)) >= 1',
    ];

    protected $guarded = ['*'];

    protected $casts = [
        'last_seen_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public static function hashFor(string $deviceId): string
    {
        return hash('sha256', 'offline-device|'.$deviceId);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(OfflineLicense::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }
}
