<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreatorIdentityVerification extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';

    public const DOCUMENT_TYPES = ['id_card', 'passport'];

    protected $guarded = ['*'];

    protected $hidden = [
        'provider_reference',
        'provider_session_id',
        'session_url',
        'stripe_account_id',
        'document_fingerprint',
        'birth_fingerprint',
    ];

    protected $casts = [
        'document_expires_on' => 'date',
        'reviewed_at' => 'datetime',
        'session_expires_at' => 'datetime',
        'checked_at' => 'datetime',
        'session_url' => 'encrypted',
        'over_18' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
