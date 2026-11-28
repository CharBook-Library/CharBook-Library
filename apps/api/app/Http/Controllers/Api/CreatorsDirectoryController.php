<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Directorio público de creadores de CharBook.
 *
 * Endpoints:
 *   GET /api/creators           → secciones de creadores agrupadas por tier
 *   GET /api/creators/books     → libros de creadores con filtro por categoría
 */
class CreatorsDirectoryController extends Controller
{
    /**
     * GET /api/creators
     * Devuelve creadores agrupados por tier para la landing del directorio.
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user('sanctum');

        // FEATURED — manualmente curados por staff
        $featured = User::query()
            ->where('creator_tier', 'featured')
            ->where('is_public_profile', true)
            ->withCount(['followers', 'booksAsCreator' => fn ($q) => $q->publiclyVisible()])
            ->withCreatorLevelData() // evita el N+1 de creator_level al serializar
            ->orderByDesc('followers_count')
            ->limit(6)
            ->get();

        // VERIFIED — creator_status approved + rol creator (excluyendo featured)
        $verified = User::query()
            ->where('creator_status', 'approved')
            ->whereHas('roles', fn ($q) => $q->where('name', 'creator'))
            ->where('creator_tier', '!=', 'featured')
            ->where('is_public_profile', true)
            ->withCount(['followers', 'booksAsCreator' => fn ($q) => $q->publiclyVisible()])
            ->withCreatorLevelData() // evita el N+1 de creator_level al serializar
            ->orderByDesc('followers_count')
            ->limit(12)
            ->get();

        // OTHERS — basic: tiene libros publicados pero no es verified ni featured
        $basic = User::query()
            ->where('is_public_profile', true)
            ->where(function ($q) {
                $q->where('creator_status', '!=', 'approved')
                    ->orWhereDoesntHave('roles', fn ($q2) => $q2->where('name', 'creator'));
            })
            ->where('creator_tier', '!=', 'featured')
            ->whereHas('booksAsCreator', fn ($q) => $q->publiclyVisible())
            ->withCount(['followers', 'booksAsCreator' => fn ($q) => $q->publiclyVisible()])
            ->withCreatorLevelData() // evita el N+1 de creator_level al serializar
            ->orderByDesc('books_as_creator_count')
            ->limit(20)
            ->get();

        // Una sola consulta de seguimiento para los TRES grupos (sin N+1).
        User::markFollowedBy($featured->concat($verified)->concat($basic), $viewer);

        return response()->json([
            'featured' => $featured->map(fn ($u) => $this->serializeCreator($u, $viewer))->values(),
            'verified' => $verified->map(fn ($u) => $this->serializeCreator($u, $viewer))->values(),
            'basic' => $basic->map(fn ($u) => $this->serializeCreator($u, $viewer))->values(),
        ]);
    }

    /**
     * GET /api/creators/books?category=fantasia&sort=trending
     * Libros publicados exclusivamente por creadores (no admin uploads),
     * con filtro opcional por slug de categoría.
     *
     * sort:
     *   trending    → más vistos en los últimos 7 días (book_views)
     *   new_creators→ obras de los creadores más recientes
     *   top_rated   → mejor reseñados (con al menos una valoración primero)
     *   most_saved  → más guardados en favoritos
     *   (default)   → destacadas + recientes
     */
    public function books(Request $request): JsonResponse
    {
        $categorySlug = $request->query('category');
        $sort = $request->query('sort');
        $page = (int) $request->query('page', 1);

        $query = Book::query()
            ->publiclyVisible() // publicado + no oculto + no soft-deleted
            ->whereNotNull('creator_id') // solo obras subidas por creadores
            ->with([
                'author:id,name,slug',
                // Precarga roles + published_books_as_creator_exists en el creador
                // para que creator_level no consulte por fila. Incluye creator_level
                // (override), creator_tier (featured) y creator_status (verified): las
                // tres columnas que necesita el accesor para dar el valor EXACTO.
                'creator' => fn ($q) => $q
                    ->select('id', 'name', 'username', 'avatar', 'creator_status', 'creator_tier', 'creator_level')
                    ->withCreatorLevelData(),
            ]);

        if ($categorySlug) {
            $query->whereHas(
                'categories',
                fn (Builder $q) => $q->where('slug', $categorySlug)
            );
        }

        match ($sort) {
            'trending' => $query
                ->withCount(['views as weekly_views_count' => fn ($q) => $q
                    ->where('last_viewed_at', '>=', now()->subDays(7))])
                ->orderByDesc('weekly_views_count')
                ->orderByDesc('views_count')
                ->orderByDesc('created_at'),
            'new_creators' => $query
                ->orderByDesc(
                    User::select('created_at')->whereColumn('users.id', 'books.creator_id')
                )
                ->orderByDesc('created_at'),
            'top_rated' => $query
                ->orderByRaw('(rating_count > 0) DESC')
                ->orderByDesc('rating_average')
                ->orderByDesc('rating_count'),
            'most_saved' => $query
                ->orderByDesc('favorites_count')
                ->orderByDesc('created_at'),
            default => $query
                ->orderByDesc('is_featured')
                ->orderByDesc('created_at'),
        };

        $books = $query
            ->paginate(24, page: $page)
            ->withQueryString();

        return response()->json([
            'data' => $books->getCollection()->map(fn (Book $b) => [
                'id' => $b->id,
                'title' => $b->title,
                'slug' => $b->slug,
                'cover' => $b->cover,
                'access_type' => $b->access_type,
                'language' => $b->language,
                'rating_average' => (float) $b->rating_average,
                'rating_count' => (int) $b->rating_count,
                'favorites_count' => (int) $b->favorites_count,
                'weekly_views' => (int) ($b->weekly_views_count ?? 0),
                'is_featured' => (bool) $b->is_featured,
                'creator' => $b->creator ? [
                    'id' => $b->creator->id,
                    'name' => $b->creator->name,
                    'username' => $b->creator->username,
                    'avatar' => $b->creator->avatar,
                    'creator_level' => $b->creator->creator_level,
                ] : null,
            ]),
            'meta' => [
                'current_page' => $books->currentPage(),
                'last_page' => $books->lastPage(),
                'per_page' => $books->perPage(),
                'total' => $books->total(),
            ],
        ]);
    }

    /**
     * GET /api/creators/categories
     * Solo las categorías que tienen al menos una obra de creador.
     */
    public function categories(): JsonResponse
    {
        $categories = Category::query()
            ->whereHas('books', fn ($q) => $q->publiclyVisible()->whereNotNull('creator_id'))
            ->withCount(['books' => fn ($q) => $q->publiclyVisible()->whereNotNull('creator_id')])
            ->orderByDesc('books_count')
            ->limit(20)
            ->get(['id', 'name', 'slug']);

        return response()->json(['data' => $categories]);
    }

    private function serializeCreator(User $u, ?User $viewer): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'username' => $u->username,
            'avatar' => $u->avatar,
            'bio' => $u->bio,
            'creator_level' => $u->creator_level,
            'stats' => [
                'followers' => (int) ($u->followers_count ?? 0),
                'books' => (int) ($u->books_as_creator_count ?? 0),
            ],
            // Marca precalculada por User::markFollowedBy (una consulta para todo
            // el directorio, propiedad transitoria no persistible); fallback
            // dormido si no se marcó.
            'is_following' => is_bool($marked = $u->viewerIsFollowing)
                ? $marked
                : ($viewer !== null && $viewer->isFollowing($u)),
            'is_me' => $viewer?->id === $u->id,
        ];
    }
}
