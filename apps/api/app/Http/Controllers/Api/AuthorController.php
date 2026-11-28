<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthorResource;
use App\Http\Resources\BookListResource;
use App\Models\Author;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthorController extends Controller
{
    /**
     * Tope duro de una respuesta sin paginar. No es una optimización prematura:
     * hoy hay pocas decenas de autores, pero `->get()` a secas crece sin límite
     * con la tabla y un día devolvería la tabla entera en una respuesta pública.
     */
    private const MAX_UNPAGINATED = 200;

    /** Tope de obras listadas en la ficha de un autor sin paginar. */
    private const MAX_BOOKS_UNPAGINATED = 100;

    /**
     * GET /api/authors
     *
     * Compatibilidad deliberada: sin `page`/`per_page` se conserva la forma
     * actual `{data: [...]}` que consume el panel de administración, pero
     * acotada. Con `page` o `per_page` se devuelve el sobre paginado estándar,
     * donde `data` sigue siendo un array: quien solo lea `.data` no se entera.
     * Si el tope recorta, `meta.truncated` lo dice —nunca en silencio—.
     */
    public function index(Request $request): JsonResponse
    {
        // Conteo público: solo obras públicamente visibles (publicado, no oculto,
        // no soft-deleted). Un autor con solo obras ocultas queda con conteo 0 —
        // se conserva la semántica actual de listar todos los autores.
        $query = Author::withCount(['books' => fn ($q) => $q->publiclyVisible()])
            ->orderBy('name')
            ->orderBy('id'); // desempate estable: sin él la paginación puede repetir filas

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = $this->normalizePerPage($request, 50, self::MAX_UNPAGINATED);

            return AuthorResource::collection(
                $query->paginate($perPage)->withQueryString()
            )->response();
        }

        $total = (clone $query)->toBase()->getCountForPagination();
        $authors = $query->limit(self::MAX_UNPAGINATED)->get();

        return AuthorResource::collection($authors)
            ->additional(['meta' => [
                'total' => $total,
                'limit' => self::MAX_UNPAGINATED,
                'truncated' => $total > self::MAX_UNPAGINATED,
            ]])
            ->response();
    }

    public function show(Author $author): JsonResponse
    {
        // Conteo y listado público: solo obras públicamente visibles.
        $author->loadCount(['books' => fn ($q) => $q->publiclyVisible()]);
        $author->load(['books' => fn ($q) => $q->publiclyVisible()
            ->with('author')
            ->orderByDesc('created_at')
            ->orderBy('id')
            ->limit(self::MAX_BOOKS_UNPAGINATED)]);

        $totalBooks = (int) $author->books_count;

        return response()->json([
            'data' => new AuthorResource($author),
            'books' => BookListResource::collection($author->books),
            'books_meta' => [
                'total' => $totalBooks,
                'limit' => self::MAX_BOOKS_UNPAGINATED,
                'truncated' => $totalBooks > self::MAX_BOOKS_UNPAGINATED,
            ],
        ]);
    }

    /** Igual que en el catálogo: el tipo se comprueba ANTES de castear. */
    private function normalizePerPage(Request $request, int $default, int $max): int
    {
        $raw = $request->input('per_page');

        if (! is_int($raw) && ! is_string($raw)) {
            return $default;
        }

        $raw = (string) $raw;
        if (! ctype_digit($raw)) {
            return $default;
        }

        return max(1, min((int) $raw, $max));
    }

    // ===== Admin =====

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'biography' => 'nullable|string',
            'photo_url' => 'nullable|url|max:500',
            'birth_year' => 'nullable|integer|between:-3000,2100',
            'death_year' => 'nullable|integer|between:-3000,2100',
            'nationality' => 'nullable|string|max:80',
        ]);
        return (new AuthorResource(Author::create($data)))->response()->setStatusCode(201);
    }

    public function update(Request $request, Author $author): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:150',
            'biography' => 'nullable|string',
            'photo_url' => 'nullable|url|max:500',
            'birth_year' => 'nullable|integer|between:-3000,2100',
            'death_year' => 'nullable|integer|between:-3000,2100',
            'nationality' => 'nullable|string|max:80',
        ]);
        $author->update($data);
        return (new AuthorResource($author))->response();
    }

    public function destroy(Author $author): JsonResponse
    {
        if ($author->books()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar: el autor tiene libros asociados.',
            ], 422);
        }
        $author->delete();
        return response()->json(['message' => 'Autor eliminado.']);
    }
}
