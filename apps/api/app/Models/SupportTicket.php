<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportTicket extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_REVIEW,
        self::STATUS_RESOLVED,
    ];

    public const CATEGORIES = [
        'technical',
        'account',
        'reading',
        'payments',
        'other',
    ];

    protected $fillable = [
        'user_id',
        'subject',
        'category',
        'description',
        'status',
        'staff_response',
        'resolved_by_id',
        'resolved_at',
    ];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_id');
    }

    public function getFolioAttribute(): string
    {
        return 'SOP-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }
}
