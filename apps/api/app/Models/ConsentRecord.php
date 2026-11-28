<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class ConsentRecord extends Model
{
    public const KINDS = ['terms', 'privacy', 'age_declaration', 'cookies', 'recurring_charge', 'biometric_identity'];

    public const ACTIONS = ['accepted', 'acknowledged', 'rejected', 'updated', 'withdrawn'];

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $fillable = [
        'uuid',
        'user_id',
        'subject_ref',
        'kind',
        'action',
        'legal_document_id',
        'document_version',
        'document_sha256',
        'choices',
        'method',
        'source',
        'occurred_at',
        'evidence_sha256',
        'prev_hash',
        'record_hash',
    ];

    protected function casts(): array
    {
        return [
            'choices' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('El historial de consentimientos es de solo inserción.');
        });

        static::deleting(function (): void {
            throw new LogicException('El historial de consentimientos es de solo inserción.');
        });
    }

    public function evidence(): HasOne
    {
        return $this->hasOne(ConsentEvidence::class, 'consent_record_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(LegalDocument::class, 'legal_document_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
