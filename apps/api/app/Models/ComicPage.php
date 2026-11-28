<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComicPage extends Model
{
    protected $fillable = [
        'book_id', 'chapter_id', 'image_url', 'image_path',
        'position', 'size', 'width', 'height',
    ];

    protected $casts = [
        'chapter_id' => 'integer',
        'position' => 'integer',
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
    ];

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function getImageLinkAttribute(): ?string
    {
        // A model accessor has no authorized viewer context. Prefer the private
        // image_path by returning no URL whenever one exists.
        return $this->image_path ? null : ($this->image_url ?: null);
    }
}
