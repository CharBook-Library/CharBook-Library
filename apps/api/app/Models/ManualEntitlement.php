<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManualEntitlement extends Model
{
    public const PLANS = ['premium', 'premium_plus'];

    public const DURATION_DAYS = [7, 30, 90, 180];

    public const CHECK_CONSTRAINTS = [
        'manual_entitlements_plan_allowed' => "plan in ('premium', 'premium_plus')",
        'manual_entitlements_period_valid' => 'ends_at > starts_at',
        'manual_entitlements_period_max_180_days' => "ends_at <= starts_at + interval '180 days'",
        'manual_entitlements_reason_present' => 'char_length(btrim(reason)) >= 3',
        'manual_entitlements_revocation_consistent' => '(revoked_at is null and revoked_by is null and revoke_reason is null) or (revoked_at is not null and revoke_reason is not null)',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function scopeCurrentlyActive(Builder $query): Builder
    {
        $now = now();

        return $query
            ->whereIn('plan', self::PLANS)
            ->whereNull('revoked_at')
            ->whereNotNull('starts_at')
            ->where('starts_at', '<=', $now)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', $now);
    }

    public function scopeNotEnded(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->where('ends_at', '>', now());
    }

    public function status(): string
    {
        $now = now();

        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->ends_at === null || $this->ends_at->lte($now) => 'expired',
            $this->starts_at === null || $this->starts_at->gt($now) => 'scheduled',
            ! in_array($this->plan, self::PLANS, true) => 'invalid',
            default => 'active',
        };
    }
}
