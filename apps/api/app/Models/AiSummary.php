<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiSummary extends Model
{
    public const KIND_CHAPTER = 'chapter';
    public const KIND_CHAPTER_RECAP = 'chapter_recap';
    public const KIND_SECTION = 'section';
    public const KIND_SECTION_RECAP = 'section_recap';

    public const STATUS_PENDING = 'pending';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'book_id',
        'kind',
        'position',
        'fingerprint',
        'status',
        'summary',
        'model',
        'input_tokens',
        'output_tokens',
        'error',
        'requested_by',
    ];

    protected $casts = [
        'position' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
    ];

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
