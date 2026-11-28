<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Alerta administrativa persistente (centro de notificaciones + historial).
 * La detección vive en los servicios de salud/seguridad; este modelo solo
 * guarda el estado y el rastro histórico.
 */
class AdminAlert extends Model
{
    public const STATUS_NEW = 'new';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_RESOLVED = 'resolved';

    public const OPEN_STATUSES = [self::STATUS_NEW, self::STATUS_ACKNOWLEDGED];

    /** critical > high > medium > low */
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    protected $fillable = [
        'code', 'severity', 'service', 'title', 'message', 'recommended_action',
        'status', 'source', 'occurrences', 'context',
        'first_seen_at', 'last_seen_at', 'acknowledged_at', 'acknowledged_by',
        'resolved_at', 'expires_at',
    ];

    protected $casts = [
        'context' => 'array',
        'occurrences' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'resolved_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
