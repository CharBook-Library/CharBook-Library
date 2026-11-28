<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    public const ACCOUNT_ACTIVE = 'active';

    public const ACCOUNT_SUSPENDED = 'suspended';

    public const ACCOUNT_BANNED = 'banned';

    public const ACCOUNT_STATUSES = [
        self::ACCOUNT_ACTIVE,
        self::ACCOUNT_SUSPENDED,
        self::ACCOUNT_BANNED,
    ];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens, HasRoles;

    protected $fillable = [
        'name',
        'email',
        'username',
        'password',
        'google_id',
        'avatar',
        'bio',
        'is_public_profile',
        // v3
        'locale',
        'trust_score',
        'creator_status',
        'creator_tier',
        // auth / seguridad / preferencias
        'creator_level',
        'stripe_customer_id',
        'stripe_account_id',
        'two_factor_enabled',
        'two_factor_methods',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'preferences',
        'subscription_tier',
        'subscription_ends_at',
        'account_status',
        'account_status_reason',
        'account_status_changed_at',
        'account_status_expires_at',
        'account_status_changed_by',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        // Alias interno de withExists() (scopeWithCreatorLevelData): lo consume el
        // accesor creator_level, pero NUNCA debe filtrarse en un User::toArray()
        // genérico. Ocultarlo no afecta las respuestas actuales (todas serializan
        // con claves explícitas) ni el acceso interno vía $this->attributes.
        'published_books_as_creator_exists',
    ];

    /**
     * Estado transitorio (por request, NO persistible): ¿el espectador actual
     * sigue a este usuario? Lo precalcula por lote markFollowedBy() para evitar
     * el N+1 de isFollowing() en listados. Es una PROPIEDAD DECLARADA, no un
     * atributo Eloquent: nunca entra en $attributes ni en un INSERT/UPDATE, no
     * queda "dirty" y no aparece en toArray(). null = aún no calculado.
     */
    public ?bool $viewerIsFollowing = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'is_public_profile' => 'boolean',
            'trust_score' => 'integer',
            'two_factor_enabled' => 'boolean',
            'two_factor_methods' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'preferences' => 'array',
            'subscription_ends_at' => 'datetime',
            'account_status_changed_at' => 'datetime',
            'account_status_expires_at' => 'datetime',
        ];
    }

    public function accountStatusChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_status_changed_by');
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class);
    }

    /** Solicitud activa del usuario (pending o changes_requested), o null. */
    public function activeCreatorApplication()
    {
        return $this->hasOne(CreatorApplication::class)
            ->whereIn('status', CreatorApplication::ACTIVE_STATUSES)
            ->latest('submitted_at');
    }

    /** Historial completo de solicitudes. */
    public function creatorApplications(): HasMany
    {
        return $this->hasMany(CreatorApplication::class)->latest('submitted_at');
    }

    /** Reportes que ESTE usuario ha hecho. */
    public function reportsMade(): HasMany
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }

    /** Es un creador activo (tiene rol creator + status approved). */
    public function isCreator(): bool
    {
        return $this->creator_status === 'approved' && $this->hasRole('creator');
    }

    /**
     * Nivel económico del creador (fuente del reparto de ingresos):
     * featured > verified > basic > none.
     *
     * Unificación creator_level ↔ creator_tier:
     *  - Si un admin fijó EXPLÍCITAMENTE la columna `creator_level`
     *    (basic/verified/featured), ese valor manda → control económico claro
     *    desde el panel admin.
     *  - Si no hay override (null/'none'), se DERIVA del estado (histórico):
     *      "featured" : badge creator_tier = 'featured'
     *      "verified" : isCreator() (rol + approved)
     *      "basic"    : tiene al menos una obra publicada
     *      "none"     : ni siquiera ha publicado
     */
    public function getCreatorLevelAttribute(): string
    {
        // Override explícito del admin (atributo crudo para no recursar el accessor).
        $explicit = $this->attributes['creator_level'] ?? null;
        if ($explicit && $explicit !== 'none') {
            return $explicit;
        }

        if ($this->creator_tier === 'featured') return 'featured';
        if ($this->isCreator()) return 'verified';
        if ($this->hasPublishedBookAsCreator()) return 'basic';
        return 'none';
    }

    /**
     * ¿Tiene al menos una obra publicada como creador? Devuelve EXACTAMENTE lo
     * mismo que `booksAsCreator()->where('is_published', true)->exists()`, pero si
     * el valor ya viene precalculado por withExists() (scopeWithCreatorLevelData,
     * atributo `published_books_as_creator_exists`) lo reutiliza y NO consulta —
     * así los listados no generan un EXISTS por fila. Los recursos individuales
     * sin precarga caen al fallback (misma consulta y mismo resultado).
     */
    private function hasPublishedBookAsCreator(): bool
    {
        if (array_key_exists('published_books_as_creator_exists', $this->attributes)) {
            return (bool) $this->attributes['published_books_as_creator_exists'];
        }

        return $this->booksAsCreator()->where('is_published', true)->exists();
    }

    /**
     * Precarga lo que necesita el accesor creator_level para NO consultar por
     * fila al serializar listados: los roles (para isCreator()/hasRole) y un
     * booleano `published_books_as_creator_exists` vía withExists() con el MISMO
     * filtro is_published=true (conserva la semántica exacta; no usa un count sin
     * filtrar). Es solo eager-loading: no cambia el contrato JSON.
     */
    public function scopeWithCreatorLevelData(Builder $query): Builder
    {
        return $query
            ->with('roles:id,name')
            // Precarga por LOTE del plan: sin esto, `Entitlements::isPremiumPlus()`
            // consultaba `subscriptions` una vez POR FILA desde CommentResource,
            // ReviewResource y ActivityResource. Medido antes de corregir: un
            // listado de comentarios pasaba de 6 a 25 consultas.
            ->with('activeSubscriptions:id,user_id,plan')
            ->with('activeManualEntitlements:id,user_id,plan,starts_at,ends_at')
            ->withExists(['booksAsCreator as published_books_as_creator_exists' => fn (Builder $b) => $b->where('is_published', true)]);
    }

    /**
     * Suscripciones VIGENTES según el filtro canónico compartido.
     *
     * El filtro va dentro de la relación a propósito: así una precarga no puede
     * volver permisiva la resolución del plan por descuido. Cargar
     * `subscriptions` a secas y leer de ahí habría dado por activas también las
     * canceladas o caducadas.
     */
    public function activeSubscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class)->canonicalActive();
    }

    public function manualEntitlements(): HasMany
    {
        return $this->hasMany(ManualEntitlement::class);
    }

    public function activeManualEntitlements(): HasMany
    {
        return $this->hasMany(ManualEntitlement::class)->currentlyActive();
    }

    // -------------------- Follow requests (perfiles privados) --------------------

    /** Solicitudes de seguimiento que ME han enviado. */
    public function incomingFollowRequests(): HasMany
    {
        return $this->hasMany(FollowRequest::class, 'target_id');
    }

    /** Solicitudes que YO he enviado. */
    public function outgoingFollowRequests(): HasMany
    {
        return $this->hasMany(FollowRequest::class, 'requester_id');
    }

    /**
     * Verifica si ESTE usuario tiene una solicitud pendiente
     * para seguir a $target.
     */
    public function hasPendingRequestTo(User|int $target): bool
    {
        $targetId = $target instanceof User ? $target->id : $target;
        return $this->outgoingFollowRequests()
            ->where('target_id', $targetId)
            ->where('status', FollowRequest::STATUS_PENDING)
            ->exists();
    }

    // -------------------- Relaciones sociales --------------------

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    /** Libros que este user (cuando es creador aprobado) ha publicado. */
    public function booksAsCreator(): HasMany
    {
        return $this->hasMany(Book::class, 'creator_id');
    }

    /** Notificaciones del centro de notificaciones (eventos rápidos). */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    /** Mensajes recibidos en la bandeja (centro de comunicaciones). */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** Widgets de perfil de creador (anuncios, tips, eventos, etc.) */
    public function creatorWidgets(): HasMany
    {
        return $this->hasMany(CreatorWidget::class);
    }

    public function favoriteBooks(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'favorites')->withTimestamps();
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function anthologies(): HasMany
    {
        return $this->hasMany(Anthology::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** Estante de lectura (libros con estado want_to_read | reading | read). */
    public function shelf(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_user')
            ->withPivot(['status', 'started_at', 'finished_at'])
            ->withTimestamps();
    }

    /** Libros que está leyendo ahora. */
    public function currentlyReading(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_user')
            ->withPivot(['status', 'started_at', 'finished_at'])
            ->withTimestamps()
            ->wherePivot('status', 'reading')
            ->orderByPivot('started_at', 'desc');
    }

    /** Libros terminados. */
    public function readBooks(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_user')
            ->withPivot(['status', 'started_at', 'finished_at'])
            ->withTimestamps()
            ->wherePivot('status', 'read')
            ->orderByPivot('finished_at', 'desc');
    }

    public function hasFavorited(Book|int $book): bool
    {
        $id = $book instanceof Book ? $book->id : $book;
        return $this->favorites()->where('book_id', $id)->exists();
    }

    // -------------------- Grafo de seguidores --------------------

    /**
     * Usuarios a los que ESTE usuario sigue.
     * follows.follower_id = yo  →  following_id = ellos
     */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'follows',
            'follower_id',
            'following_id'
        )->withTimestamps();
    }

    /**
     * Usuarios que siguen a ESTE usuario.
     * follows.following_id = yo  →  follower_id = ellos
     */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'follows',
            'following_id',
            'follower_id'
        )->withTimestamps();
    }

    public function isFollowing(User|int $user): bool
    {
        $id = $user instanceof User ? $user->id : $user;
        return $this->following()->where('users.id', $id)->exists();
    }

    /**
     * De un conjunto de IDs, cuáles sigue ESTE usuario. UNA sola consulta a
     * `follows`, acotada a esos IDs (no carga toda la tabla). Base para eliminar
     * el N+1 de isFollowing() al serializar listados.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, int>
     */
    public function followingIdsAmong(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return $this->following()
            ->whereIn('users.id', $userIds)
            ->pluck('users.id')
            ->all();
    }

    /**
     * Marca en cada usuario del conjunto si $viewer lo sigue, resolviendo el
     * conjunto de seguidos con UNA sola consulta acotada a esos IDs. El resultado
     * se guarda como atributo transitorio por instancia (`viewer_is_following`),
     * que UserCardResource / la serialización de creadores leen en memoria — así
     * la respuesta no ejecuta un EXISTS por fila. Sin viewer → todos false (0
     * consultas). Es estado por request (nada estático que se filtre entre peticiones).
     *
     * @param  iterable<int, mixed>  $users
     */
    public static function markFollowedBy(iterable $users, ?self $viewer): void
    {
        $models = collect($users)->filter(fn ($u) => $u instanceof self)->values();
        if ($models->isEmpty()) {
            return;
        }

        $followed = $viewer !== null
            ? array_fill_keys($viewer->followingIdsAmong($models->pluck('id')->all()), true)
            : [];

        foreach ($models as $u) {
            // Propiedad declarada (no atributo): imposible de persistir.
            $u->viewerIsFollowing = $viewer !== null && isset($followed[$u->getKey()]);
        }
    }

    // -------------------- Bloqueos --------------------

    /** Usuarios que YO he bloqueado. */
    public function blockedUsers(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'user_blocks',
            'blocker_id',
            'blocked_id'
        )->withTimestamps();
    }

    public function hasBlocked(User|int $user): bool
    {
        $id = $user instanceof User ? $user->id : $user;
        return $this->blockedUsers()->where('users.id', $id)->exists();
    }

    // -------------------- Username auto-generation --------------------

    /**
     * Genera un username único a partir del email o nombre.
     * Útil para signups OAuth donde el provider no devuelve handle.
     */
    public static function generateUniqueUsername(string $base): string
    {
        // Saneamos: lowercase, solo a-z0-9_, trimmed
        $base = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', $base));
        if (mb_strlen($base) < 3) {
            $base = 'user' . substr(uniqid(), -6);
        }
        if (mb_strlen($base) > 24) {
            $base = mb_substr($base, 0, 24);
        }

        $candidate = $base;
        $suffix = 0;
        while (static::where('username', $candidate)->exists()) {
            $suffix++;
            $candidate = mb_substr($base, 0, 24) . $suffix;
        }
        return $candidate;
    }
}
