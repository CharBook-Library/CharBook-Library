<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CopyrightNotice extends Model
{
    public const STATUSES = ['received', 'in_review', 'content_removed', 'rejected', 'counter_received', 'restored', 'closed'];

    public const STATUS_LABELS = [
        'received' => 'Recibido',
        'in_review' => 'En revisión',
        'content_removed' => 'Contenido retirado',
        'rejected' => 'Rechazado (no cumple requisitos)',
        'counter_received' => 'Contra-aviso recibido',
        'restored' => 'Contenido restablecido',
        'closed' => 'Cerrado',
    ];

    protected $fillable = [
        'reference',
        'status',
        'content_url',
        'book_id',
        'content_owner_id',
        'work_description',
        'facts',
        'filer_name',
        'filer_capacity',
        'represented_name',
        'email',
        'alt_email',
        'phone',
        'address',
        'sworn_statement',
        'penalty_acknowledged',
        'ip_address',
        'user_agent',
        'counter_notice',
        'counter_received_at',
        'content_removed_at',
        'resolved_at',
        'admin_notes',
        'handled_by',
    ];

    protected function casts(): array
    {
        return [
            'sworn_statement' => 'boolean',
            'penalty_acknowledged' => 'boolean',
            'counter_notice' => 'array',
            'counter_received_at' => 'datetime',
            'content_removed_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function contentOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'content_owner_id');
    }
}
