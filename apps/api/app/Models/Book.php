<?php

namespace App\Models;

use App\Services\Covers\CoverMirror;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Laravel\Scout\Searchable;

class Book extends Model
{
    use HasFactory, Searchable, SoftDeletes;

    /**
     * Nombre del índice Meilisearch.
     */
    public function searchableAs(): string
    {
        return 'books';
    }

    /**
     * Solo libros PÚBLICAMENTE VISIBLES van al índice: publicados, NO ocultos y NO
     * eliminados lógicamente (misma política que scopePubliclyVisible /
     * assertPubliclyReadable). Se comprueba ! trashed() de forma EXPLÍCITA en vez
     * de confiar en que Scout o el global scope lo excluyan indirectamente.
     * Cast explícito por si los flags llegan como null o int.
     */
    public function shouldBeSearchable(): bool
    {
        return $this->isPubliclyReadable();
    }

    /**
     * Política pública canónica para una instancia YA resuelta, gemela de
     * `scopePubliclyVisible()` (que es su versión en consulta).
     *
     * Vive aquí y no en cada controlador a propósito: la condición estaba
     * duplicada como método privado en BookController y ReadingController, y
     * AUSENTE en los endpoints satélite (reseñas, comentarios, afiliados), que
     * por eso servían contenido de libros ocultos.
     */
    public function isPubliclyReadable(): bool
    {
        return (bool) $this->is_published && ! $this->is_hidden && ! $this->trashed();
    }

    /**
     * Datos que se indexan en Meilisearch.
     * Cuidamos de incluir solo lo necesario para búsqueda + ranking.
     */
    public function toSearchableArray(): array
    {
        $this->loadMissing(['author:id,name,slug', 'categories:id,name,slug']);

        return [
            'id' => (int) $this->id,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'description' => $this->description,
            'author_name' => $this->author?->name,
            'author_slug' => $this->author?->slug,
            'category_names' => $this->categories->pluck('name')->toArray(),
            'category_slugs' => $this->categories->pluck('slug')->toArray(),
            'language' => $this->language,
            'access_type' => $this->access_type,
            'publication_year' => $this->publication_year,
            'isbn_10' => $this->isbn_10,
            'isbn_13' => $this->isbn_13,
            'is_featured' => $this->is_featured,
            // Para ranking
            'views_count' => (int) $this->views_count,
            'total_readings_count' => (int) $this->total_readings_count,
            'rating_average' => (float) $this->rating_average,
            'rating_count' => (int) $this->rating_count,
            'created_at_ts' => $this->created_at?->timestamp,
        ];
    }

    protected $fillable = [
        'title',
        'slug',
        'subtitle',
        'description',
        'synopsis',
        'author_id',
        'creator_id',
        'cover_url',
        'cover_path',
        'file_url',
        'file_path',
        'file_type',
        'file_size',
        'access_type',
        'allow_download',
        'allow_ai_summaries',
        'price',
        'isbn_10',
        'isbn_13',
        'google_books_id',
        'open_library_id',
        'publisher',
        'publication_year',
        'language',
        'pages',
        'views_count',
        'total_readings_count',
        'downloads_count',
        'favorites_count',
        'rating_average',
        'rating_count',
        'is_published',
        'is_featured',
        'monetization',
        'in_unlimited_catalog',
        // Campos del flujo de creador (autopublicación)
        'content_type',
        'age_rating',
        'tags',
        'copyright_holder',
        'is_original',
        'submission_status',
        // Moderación y destacados (panel admin)
        'is_hidden',
        'is_sensitive',
        'mod_notes',
        'is_pinned',
        'is_recommended',
        'is_trending',
        'hidden_at',
        'hidden_by',
        // Wizard de creación de obras
        'work_format',
        'parent_category_id',
        'subcategory_id',
        'schedule_at',
        'comments_mode',
        'ratings_enabled',
        'seo_title',
        'seo_description',
        'seo_keywords',
        'author_note_start',
        'author_note_end',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'rating_average' => 'decimal:2',
        'is_published' => 'boolean',
        'is_featured' => 'boolean',
        'allow_download' => 'boolean',
        'download_consent_at' => 'datetime',
        'allow_ai_summaries' => 'boolean',
        'publication_year' => 'integer',
        'pages' => 'integer',
        'file_size' => 'integer',
        'views_count' => 'integer',
        'total_readings_count' => 'integer',
        'downloads_count' => 'integer',
        'favorites_count' => 'integer',
        'rating_count' => 'integer',
        'tags' => 'array',
        'is_original' => 'boolean',
        'is_hidden' => 'boolean',
        'is_sensitive' => 'boolean',
        'is_pinned' => 'boolean',
        'is_recommended' => 'boolean',
        'is_trending' => 'boolean',
        'hidden_at' => 'datetime',
        'schedule_at' => 'datetime',
        'ratings_enabled' => 'boolean',
        'seo_keywords' => 'array',
        'monetization' => 'array',
        'in_unlimited_catalog' => 'boolean',
        'work_coin_price' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (Book $book) {
            if (empty($book->slug)) {
                $base = Str::slug($book->title);
                $slug = $base;
                $i = 1;
                while (static::withTrashed()->where('slug', $slug)->exists()) {
                    $slug = $base.'-'.$i++;
                }
                $book->slug = $slug;
            }
        });

        static::saving(function (Book $book) {
            if ($book->isDirty('allow_download')) {
                $book->download_consent_at = $book->allow_download ? now() : null;
                $book->download_consent_by = $book->allow_download ? auth()->id() : null;
            }
        });
    }

    // -------------------- Relaciones --------------------

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    /** User aprobado como creador que subió esta obra (puede ser null). */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'book_category');
    }

    /**
     * Sincroniza las categorías y REINDEXA el libro con ellas ya cargadas.
     *
     * Existe porque `categories()->sync()` no dispara eventos de modelo, así que
     * Scout nunca vuelve a indexar: el documento se queda con las categorías que
     * hubiera en el momento de guardar —vacías si el libro se acababa de crear—.
     * El síntoma es que `?search=x&category=y` devuelve vacío mientras
     * `?category=y` (rama SQL) sí encuentra el mismo libro.
     *
     * Trampa a evitar: tras `create()` la relación queda CACHEADA VACÍA en la
     * instancia, de modo que `loadMissing()` no la refresca y se volvería a
     * indexar un array vacío. Por eso aquí se usa `load()`, que fuerza la
     * recarga desde la base.
     *
     * @param  list<int>  $categoryIds
     */
    public function syncCategoriesAndReindex(array $categoryIds): void
    {
        $this->categories()->sync($categoryIds);
        $this->load('categories');

        // Guarda obligatoria: `searchable()` a ciegas indexaría también un libro
        // oculto, despublicado o en cuarentena.
        if ($this->shouldBeSearchable()) {
            $this->searchable();
        } else {
            $this->unsearchable();
        }
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function favoritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'favorites')->withTimestamps();
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(BookView::class);
    }

    public function affiliateLinks(): HasMany
    {
        return $this->hasMany(AffiliateLink::class)
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id');
    }

    /** Capítulos de la obra (work_format = serie). */
    public function chapters(): HasMany
    {
        return $this->hasMany(Chapter::class)->orderBy('position');
    }

    /** Páginas de cómic (work_format = comic). */
    public function comicPages(): HasMany
    {
        return $this->hasMany(ComicPage::class)->orderBy('position');
    }

    /** Comentarios estilo WEBTOON a nivel de obra. */
    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    /**
     * Sesiones de importación de libros (EPUB/DOCX/TXT → capítulos).
     * Necesaria para el scoped binding de la ruta anidada
     * `GET /me/works/{work}/imports/{import}` — sin esto Laravel lanza
     * "Call to undefined method Book::imports()" y el polling de estado da 500.
     */
    public function imports(): HasMany
    {
        return $this->hasMany(ChapterImport::class);
    }

    // -------------------- Scopes --------------------

    public function scopePublished(Builder $q): Builder
    {
        return $q->where('is_published', true);
    }

    /**
     * Visibilidad PÚBLICA canónica (idéntica a assertPubliclyReadable): publicado,
     * NO oculto y NO soft-deleted. El deleted_at IS NULL se declara EXPLÍCITO (no se
     * confía solo en el global scope) porque la hidratación de Scout usa
     * withTrashed() y removería ese scope. is_hidden es boolean NOT NULL default
     * false, así que where('is_hidden', false) es exacto.
     */
    public function scopePubliclyVisible(Builder $q): Builder
    {
        return $q->where('is_published', true)
            ->where('is_hidden', false)
            ->whereNull($this->getQualifiedDeletedAtColumn());
    }

    /**
     * Versión de INSTANCIA de scopePubliclyVisible() (misma política canónica):
     * publicado, no oculto y no soft-deleted. La usan los controladores de archivo/
     * paywall/URL firmada sobre el modelo ya resuelto por route-model-binding
     * (el scope es de consulta y no aplica a una instancia cargada).
     */
    public function isPubliclyVisible(): bool
    {
        return (bool) $this->is_published && ! $this->is_hidden && ! $this->trashed();
    }

    public function scopeFree(Builder $q): Builder
    {
        return $q->where('access_type', 'free');
    }

    public function scopePremium(Builder $q): Builder
    {
        return $q->where('access_type', 'premium');
    }

    public function scopePaidContent(Builder $q): Builder
    {
        return $q->where(function (Builder $paid) {
            $paid->where(fn (Builder $work) => $work->where('work_format', 'libro_completo')->where('work_coin_price', '>', 0))
                ->orWhereHas('chapters', fn (Builder $chapter) => $chapter->where('is_published', true)->where('coin_price', '>', 0));
        });
    }

    public function isPaidWork(): bool
    {
        return $this->work_format === 'libro_completo' && (int) $this->work_coin_price > 0;
    }

    public function scopeFeatured(Builder $q): Builder
    {
        return $q->where('is_featured', true);
    }

    public function scopePopular(Builder $q): Builder
    {
        return $q->orderByDesc('views_count');
    }

    public function scopeRecent(Builder $q): Builder
    {
        return $q->orderByDesc('created_at');
    }

    /**
     * Búsqueda LIKE — temporal hasta que esté Meilisearch (Fase 3).
     */
    public function scopeSearch(Builder $q, ?string $term): Builder
    {
        if (! $term) {
            return $q;
        }

        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';

        return $q->where(function ($w) use ($like) {
            $w->where('title', 'ILIKE', $like) // ILIKE = case-insensitive en Postgres
                ->orWhere('description', 'ILIKE', $like)
                ->orWhere('isbn_10', $like)
                ->orWhere('isbn_13', $like)
                ->orWhereHas('author', fn ($a) => $a->where('name', 'ILIKE', $like));
        });
    }

    // -------------------- Accesores --------------------

    /**
     * URL pública de la portada (URL externa, S3/R2 path, o null).
     */
    public function getCoverAttribute(): ?string
    {
        $path = (string) $this->cover_path;

        if ($this->cover_url && $path !== '') {
            if (CoverMirror::isMirrorOf($path, $this->cover_url)) {
                return app(\App\Services\MediaStorage::class)->coverUrl($path);
            }
            if (str_ends_with((string) parse_url($this->cover_url, PHP_URL_PATH), '/storage/'.ltrim($path, '/'))) {
                return app(\App\Services\MediaStorage::class)->coverUrl($path);
            }
        }
        if ($this->cover_url) {
            return $this->cover_url;
        }
        if ($path !== '') {
            return app(\App\Services\MediaStorage::class)->coverUrl($path);
        }

        return null;
    }

    /**
     * URL del archivo del libro (firmada si está en R2).
     */
    public function getFileLinkAttribute(): ?string
    {
        // Internal files require a policy-checked API proxy. This accessor has no
        // viewer context and must never mint a bearer URL directly to private R2.
        if ($this->file_path) {
            return null;
        }

        if ($this->file_url) {
            return $this->file_url;
        }

        return null;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
