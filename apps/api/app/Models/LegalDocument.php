<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class LegalDocument extends Model
{
    public const TYPES = ['terms', 'privacy', 'cookies'];

    protected $fillable = [
        'type',
        'version',
        'title',
        'summary',
        'content',
        'content_sha256',
        'requires_acceptance',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'requires_acceptance' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Una versión publicada de un documento legal no se puede modificar.');
        });

        static::deleting(function (): void {
            throw new LogicException('Una versión publicada de un documento legal no se puede borrar.');
        });
    }

    public function decodedContent(): array
    {
        $decoded = json_decode($this->content, true);

        return is_array($decoded) ? $decoded : [];
    }
}
