<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class ConsentEvidence extends Model
{
    protected $table = 'consent_evidence';

    protected $primaryKey = 'consent_record_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'consent_record_id',
        'ip_address',
        'user_agent',
        'email_hmac',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('La evidencia de un consentimiento no se puede modificar.');
        });
    }
}
