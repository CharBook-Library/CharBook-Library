<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBookRequest;
use App\Http\Requests\UpdateBookRequest;
use App\Http\Resources\BookListResource;
use App\Http\Resources\BookResource;
use App\Models\Book;
use App\Services\BookAccessPolicy;
use App\Services\BookViewService;
use App\Services\FileGuard;
use App\Services\MediaStorage;
use App\Services\RemoteFileFetcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\CommunicationException;
use Meilisearch\Exceptions\TimeOutException;
use Psr\Http\Client\NetworkExceptionInterface;

class BookController extends Controller
{
    // =========================================================
    // ============ ENDPOINTS PÚBLICOS ============
    // =========================================================

    public function index(Request $request): JsonResponse
    {
        $term = $this->textInput($request, 'search') ?? '';
        $perPage = $this->normalizePerPage($request);

        // ===== Con búsqueda → Meilisearch, con degradación segura a SQL =====
        if ($term !== '' && $this->textInput($request, 'access_type') !== 'paid') {
            $results = null;

            try {
                // ->query() aplica la visibilidad pública canónica en la HIDRATACIÓN
                // desde PostgreSQL (defensa ante un índice desincronizado que aún
                // contenga obras ocultas/despublicadas).
                $builder = Book::search($term)
                    ->query(fn (Builder $q) => $q->publiclyVisible());

                // Filtros vía Meilisearch (construcción en memoria, no ejecuta)
                if ($slug = $this->textInput($request, 'category')) {
                    $builder->where('category_slugs', $slug);
                }
                if ($slug = $this->textInput($request, 'author')) {
                    $builder->where('author_slug', $slug);
                }
                if ($accessType = $this->textInput($request, 'access_type')) {
                    $builder->where('access_type', $accessType);
                }
                if ($lang = $this->textInput($request, 'language')) {
                    $builder->where('language', $lang);
                }

                // Materialización de Scout: incluye la búsqueda remota en Meilisearch
                // Y la hidratación de modelos con Eloquent, así que puede lanzar tanto
                // errores del motor como errores de DB/programación. Por eso NO se
                // degrada de forma indiscriminada: el catch clasifica la excepción.
                $results = $builder->paginate($perPage)->withQueryString();
            } catch (\Throwable $e) {
                // Solo se activa el fallback si isSearchEngineUnavailable() reconoce
                // una indisponibilidad REAL del motor (red/timeout/5xx). Cualquier
                // otro error (4xx, DB, hidratación, programación) se re-lanza.
                if (! $this->isSearchEngineUnavailable($e)) {
                    throw $e;
                }
                // Log seguro: solo la clase de excepción (sin mensaje, host ni token).
                Log::warning('Book search engine unavailable; falling back to SQL.', [
                    'engine_exception' => $e::class,
                ]);
            }

            // FUERA del try: la carga de autores (DB) y la serialización se ejecutan
            // aparte para que un fallo suyo se propague, no se enmascare como fallback.
            if ($results !== null) {
                $results->load(['author:id,name,slug']);

                return BookListResource::collection($results)->response();
            }
            // Meilisearch caído → cae al catálogo SQL de abajo con el término.
        }

        // ===== Sin búsqueda (o fallback) → query Eloquent acotada =====
        return $this->sqlCatalog($request, $term, $perPage);
    }

    /**
     * Catálogo por Eloquent: reutilizado por la rama sin búsqueda y por el fallback
     * cuando Meilisearch no está disponible. Aplica la visibilidad pública canónica
     * (publiclyVisible: publicado + no oculto + no soft-deleted), conserva filtros y
     * orden, y siempre pagina (resultado acotado). applySqlSearch() es una búsqueda
     * SQL portable con bindings (no ILIKE) y no-op cuando $term === ''.
     */
    private function sqlCatalog(Request $request, string $term, int $perPage): JsonResponse
    {
        $query = Book::publiclyVisible()->with(['author:id,name,slug']);
        $this->applySqlSearch($query, $term);

        if ($slug = $this->textInput($request, 'category')) {
            $query->whereHas('categories', fn ($q) => $q->where('slug', $slug));
        }
        if ($slug = $this->textInput($request, 'author')) {
            $query->whereHas('author', fn ($q) => $q->where('slug', $slug));
        }
        if ($accessType = $this->textInput($request, 'access_type')) {
            $accessType === 'paid'
                ? $query->paidContent()
                : $query->where('access_type', $accessType);
        }
        if ($lang = $this->textInput($request, 'language')) {
            $query->where('language', $lang);
        }

        match ($this->textInput($request, 'sort') ?? 'recent') {
            'popular' => $query->orderByDesc('views_count'),
            'rating'  => $query->orderByDesc('rating_average')->orderByDesc('rating_count'),
            'title'   => $query->orderBy('title'),
            default   => $query->orderByDesc('created_at'),
        };

        return BookListResource::collection(
            $query->paginate($perPage)->withQueryString()
        )->response();
    }

    /**
     * GET /api/books/search-instant?q=...
     * Top resultados (sin paginar) para el dropdown de búsqueda instantánea.
     * Degrada a una búsqueda SQL acotada (limit 8) si Meilisearch no responde.
     */
    public function searchInstant(Request $request): JsonResponse
    {
        $term = $this->textInput($request, 'q');
        if ($term === null) {
            return response()->json(['data' => []]);
        }

        $books = null;

        try {
            // Materialización de Scout (búsqueda remota + hidratación Eloquent).
            // ->query() aplica la visibilidad pública en la hidratación. El fallback
            // solo se activa si el catch reconoce indisponibilidad real del motor.
            $books = Book::search($term)
                ->query(fn (Builder $q) => $q->publiclyVisible())
                ->take(8)
                ->get();
        } catch (\Throwable $e) {
            // Cualquier error que NO sea indisponibilidad real del motor se re-lanza.
            if (! $this->isSearchEngineUnavailable($e)) {
                throw $e;
            }
            Log::warning('Book search engine unavailable; falling back to SQL.', [
                'engine_exception' => $e::class,
            ]);
        }

        if ($books !== null) {
            // Carga de autores (DB) FUERA del try: un fallo aquí debe propagarse.
            $books->load('author:id,name,slug');
        } else {
            // Fallback SQL acotado (fuera del bloque que captura el fallo de Scout).
            $query = Book::publiclyVisible()->with('author:id,name,slug');
            $this->applySqlSearch($query, $term);
            $books = $query->limit(8)->get();
        }

        return BookListResource::collection($books)->response();
    }

    /**
     * Búsqueda SQL PORTABLE para el fallback (no usa ILIKE, que es solo de
     * PostgreSQL): LOWER(col) LIKE lower(term) con ESCAPE explícito, todo con
     * bindings (sin interpolar SQL). Case-insensitive en PostgreSQL y SQLite.
     * No-op cuando el término está vacío. No expone el motor externo.
     */
    private function applySqlSearch(Builder $query, string $term): void
    {
        if ($term === '') {
            return;
        }

        // Escapa el escape y los comodines LIKE, luego minúsculas (multibyte).
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
        $like = '%'.mb_strtolower($escaped).'%';

        $query->where(function (Builder $w) use ($like) {
            $w->whereRaw('LOWER(title) LIKE ? ESCAPE ?', [$like, '\\'])
                ->orWhereRaw('LOWER(description) LIKE ? ESCAPE ?', [$like, '\\'])
                ->orWhereHas('author', fn (Builder $a) => $a->whereRaw('LOWER(name) LIKE ? ESCAPE ?', [$like, '\\']));
        });
    }

    /**
     * ¿La excepción representa una INDISPONIBILIDAD real del motor de búsqueda
     * (Meilisearch)? Clasificación estricta por clases reales instaladas
     * (meilisearch-php v1.16), recorriendo la cadena de previous:
     *   - CommunicationException  → red/conexión (envuelve NetworkExceptionInterface)
     *   - NetworkExceptionInterface (PSR-18) → red, por si llegara sin envolver
     *   - TimeOutException        → timeout
     *   - ApiException con 5xx    → error de servidor del motor
     * Un ApiException 4xx (consulta/filtro/config inválidos), un QueryException/
     * PDOException (hidratación/DB), un TypeError/Error o cualquier otra excepción
     * NO se consideran caída del buscador y se re-lanzan. No se compara por texto.
     */
    private function isSearchEngineUnavailable(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof CommunicationException
                || $cause instanceof TimeOutException
                || $cause instanceof NetworkExceptionInterface) {
                return true;
            }

            if ($cause instanceof ApiException) {
                // Solo 5xx degrada; 4xx (consulta/config) se re-lanza.
                return $cause->httpStatus >= 500 && $cause->httpStatus <= 599;
            }
        }

        return false;
    }

    /**
     * Normaliza per_page de forma determinista y segura:
     *   ausente / no numérico / negativo / decimal / 0 → default (12)
     *   entero 1..60 → se conserva; > 60 → 60.
     * Nunca produce LIMIT 0, negativo ni sin límite. No cambia el contrato JSON.
     */
    /**
     * Devuelve un parámetro de texto SOLO si llegó como escalar usable; en
     * cualquier otro caso, null.
     *
     * Existe por la misma razón que la guarda de tipo de normalizePerPage():
     * `?search[]=x` llega como array y `(string) $array` es un
     * «Array to string conversion» que Laravel convierte en ErrorException,
     * o sea un 500 público sin autenticación y trivial de disparar.
     *
     * Política: un tipo inesperado se IGNORA (como si el parámetro no viniera),
     * nunca revienta y nunca se cuela como filtro a medias —un array pasado a
     * `where('slug', $x)` vaciaba el catálogo en silencio—.
     */
    private function textInput(Request $request, string $key): ?string
    {
        $raw = $request->input($key);

        // bool y null quedan fuera a propósito: de una query string nunca llegan,
        // y aceptarlos solo abriría conversiones sorpresa.
        if (! is_string($raw) && ! is_int($raw) && ! is_float($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        return $value === '' ? null : $value;
    }

    private function normalizePerPage(Request $request, int $default = 12, int $max = 60): int
    {
        $raw = $request->input('per_page');

        // PRIMERO el tipo: solo int o string son aceptables. Cualquier otro valor
        // no escalar (array `per_page[]=5`, array anidado, objeto, null/ausente,
        // float) → default, SIN convertir a string (evita "Array to string
        // conversion"/ErrorException). Sin supresión de errores.
        if (! is_int($raw) && ! is_string($raw)) {
            return $default;
        }

        $raw = (string) $raw; // seguro: ya confirmado int o string

        // ctype_digit acepta SOLO dígitos: descarta '', negativos ('-5'),
        // decimales ('12.0'), signos ('+5') y texto ('abc') → default.
        if (! ctype_digit($raw)) {
            return $default;
        }

        $value = (int) $raw;

        return $value < 1 ? $default : min($value, $max);
    }

    public function featured(): JsonResponse
    {
        // publiclyVisible(): publicado + no oculto + no soft-deleted (política pública
        // canónica). Se conservan scope featured(), eager-load, límite y orden.
        return BookListResource::collection(
            Book::publiclyVisible()->featured()->with('author:id,name,slug')->limit(12)->get()
        )->response();
    }

    public function recent(): JsonResponse
    {
        return BookListResource::collection(
            Book::publiclyVisible()->with('author:id,name,slug')->recent()->limit(12)->get()
        )->response();
    }

    public function popular(): JsonResponse
    {
        return BookListResource::collection(
            Book::publiclyVisible()->with('author:id,name,slug')->popular()->limit(12)->get()
        )->response();
    }

    public function show(Book $book): JsonResponse
    {
        $this->assertPubliclyReadable($book);

        $book->load(['author', 'categories', 'affiliateLinks', 'creator']);
        return (new BookResource($book))->response();
    }

    public function recordView(Request $request, Book $book, BookViewService $views): JsonResponse
    {
        $this->assertPubliclyReadable($book);

        $data = $request->validate([
            'visitor_key' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json([
            'data' => $views->record(
                $book,
                $request->user('sanctum'),
                $data['visitor_key'] ?? null,
                $request
            ),
        ]);
    }

    /**
     * GET /api/books/{slug}/file-proxy
     * Stream del archivo (PDF/EPUB), evita CORS para el lector.
     */
    public function fileProxy(Request $request, Book $book, RemoteFileFetcher $remoteFiles)
    {
        $hasValidSignature = $request->hasValidSignature() || $request->hasValidSignature(false);
        $policy = app(BookAccessPolicy::class);

        // Resolución CANÓNICA única (mismo resolver que usó la firma): disco + path +
        // existencia + fingerprint del objeto real.
        $resolved = $policy->resolveBookFile($book);

        // Identidad INMUTABLE: en rutas firmadas, el fingerprint 'v' debe coincidir con
        // el objeto canónico ACTUAL. Va dentro de la firma (manipularlo la invalida);
        // esto revoca una URL emitida antes de SUSTITUIR/mover el archivo. 404: el
        // archivo de esa identidad ya no está disponible. Un fingerprint vacío (objeto
        // irresoluble) nunca coincide → fail-closed.
        if ($hasValidSignature) {
            abort_unless(
                $resolved['fingerprint'] !== '' && hash_equals($resolved['fingerprint'], (string) $request->query('v')),
                404,
            );
        }

        if ($request->routeIs('books.file-proxy.owner')) {
            // Vista previa del propietario o staff: la identidad va firmada en la
            // URL y se vuelve a validar en cada solicitud; el objeto sigue privado
            // en R2 y nunca se entrega una URL directa del bucket.
            $viewer = app(\App\Services\SignedMediaViewer::class)->resolve($request);
            abort_unless($policy->canBypassVisibility($viewer, $book), 404);
        } elseif ($request->routeIs('books.file-proxy.private')) {
            // Ruta PRIVADA (firmada + auth:sanctum + account.active): la URL está
            // LIGADA a un destinatario ('u' firmado), con validación de formato
            // estricta (defensa adicional; la firma ya cubre la manipulación). Exige
            // que el solicitante sea ese usuario y re-ejecuta la puerta COMPLETA
            // (visibilidad + entitlement o propietario/staff) EN VIVO. Copiada por
            // otro → 403; sin sesión → 401 (middleware); entitlement revocado → 403.
            abort_unless($this->signedRecipientMatches($request), 403);
            $policy->assertFileAccess($request->user(), $book);
        } else {
            // Rutas PÚBLICAS (directa o firmada): SOLO archivos REALMENTE públicos
            // (visibles y gratuitos, sin capítulos de pago ni catálogo ilimitado),
            // revalidados en CADA solicitud. Una firma emitida antes de moderar o
            // antes de volverse de pago deja de servir: 404 no divulga la obra; 403
            // indica que hay que usar la ruta segura. Cierra el bypass económico de
            // compartir una URL pública firmada de una obra premium.
            abort_unless($book->isPubliclyVisible(), 404);
            abort_unless($policy->isTrulyPublicFile($book), 403, 'Usa la ruta segura para acceder a este archivo.');
        }

        $contentType = match ($book->file_type) {
            'pdf'  => 'application/pdf',
            'epub' => 'application/epub+zip',
            default => 'application/octet-stream',
        };
        $filename = "{$book->slug}." . ($book->file_type ?: 'bin');
        $headers = [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control' => $hasValidSignature
                ? 'private, no-store'
                : 'public, max-age=86400',
        ];
        if (! $hasValidSignature) {
            $headers['Access-Control-Allow-Origin'] = '*';
        }

        // 1) Objeto en su DISCO CANÓNICO resuelto (el mismo que respaldó la firma):
        //    se entrega desde ahí, no por un escaneo "public y luego R2".
        if ($resolved['exists']) {
            return Storage::disk($resolved['disk'])->download($resolved['path'], $filename, $headers);
        }

        // 2) file_url que apunta a un archivo LOCAL (vía /storage/) → disco public.
        $localFromUrl = $book->file_url ? $this->resolveLocalStoragePath($book->file_url) : null;
        if (! app()->environment('production')
            && $localFromUrl !== null
            && Storage::disk('public')->exists($localFromUrl)) {
            return Storage::disk('public')->download($localFromUrl, $filename, $headers);
        }

        if (! $book->file_url) {
            abort(404, 'Archivo no disponible.');
        }

        // 3) URL externa (archive.org, openlibrary, gutenberg…) → stream con cURL
        try {
            $remote = $remoteFiles->fetch($book->file_url);

            return response()
                ->download($remote['path'], $filename, $headers)
                ->deleteFileAfterSend(true);
        } catch (\InvalidArgumentException) {
            abort(403, 'El origen externo del archivo no está permitido.');
        } catch (\Throwable $e) {
            \Log::warning('fileProxy externo no disponible.', [
                'book_id' => $book->id,
                'exception' => $e::class,
            ]);

            return response()->json([
                'message' => 'No se pudo obtener el archivo del origen externo.',
            ], 502);
        }
    }

    /**
     * Si el `file_url` apunta a un archivo local (relativo o absoluto al mismo
     * server), devuelve la ruta relativa dentro del disco `public`.
     */
    private function resolveLocalStoragePath(string $url): ?string
    {
        // Quita el host si la URL apunta a este mismo server
        $appUrl = rtrim(config('app.url', ''), '/');
        $candidates = [$appUrl, 'http://localhost:8000', 'http://127.0.0.1:8000'];
        foreach ($candidates as $base) {
            if ($base && str_starts_with($url, $base)) {
                $path = substr($url, strlen($base));
                if (str_starts_with($path, '/storage/')) {
                    return substr($path, strlen('/storage/'));
                }
            }
        }
        // URL relativa
        if (str_starts_with($url, '/storage/')) {
            return substr($url, strlen('/storage/'));
        }
        return null;
    }

    private function assertPubliclyReadable(Book $book): void
    {
        // Política canónica centralizada en el modelo (gemela de publiclyVisible).
        abort_if(! $book->isPubliclyReadable(), 404);
    }

    /**
     * ¿El parámetro firmado 'u' identifica EXACTAMENTE al usuario autenticado?
     * Validación estricta (defensa adicional a la firma). Lee el valor CRUDO de la
     * query (antes de que TrimStrings/ConvertEmptyStringsToNull lo normalicen), de modo
     * que se exige representación decimal canónica REAL: 'u' debe ser solo dígitos —
     * descarta arrays, cadena vacía, signos, ESPACIOS, decimales, notación científica y
     * ceros a la izquierda ('01') — y coincidir EXACTAMENTE con el id emitido. La
     * comparación es como string → sin overflow ni límite en PHP_INT_MAX.
     */
    private function signedRecipientMatches(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }

        // Valor CRUDO desde la query original (no la InputBag ya trimeada).
        parse_str((string) $request->server('QUERY_STRING'), $params);
        $raw = $params['u'] ?? null;

        if (! is_string($raw) || $raw === '' || ! ctype_digit($raw)) {
            return false;
        }

        return hash_equals((string) $user->getAuthIdentifier(), $raw);
    }

    // =========================================================
    // ============ ENDPOINTS ADMIN ============
    // =========================================================

    /**
     * GET /api/admin/books — listado admin (incluye no publicados, eliminados)
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $query = Book::query()
            ->with(['author:id,name,slug', 'categories:id,name,slug'])
            ->search($request->input('search'));

        if ($request->boolean('with_trashed')) {
            $query->withTrashed();
        }
        if ($accessType = $request->input('access_type')) {
            $query->where('access_type', $accessType);
        }
        if ($request->has('is_published')) {
            $query->where('is_published', $request->boolean('is_published'));
        }

        $query->orderByDesc('created_at');

        $perPage = min((int) $request->input('per_page', 20), 100);
        return BookListResource::collection(
            $query->paginate($perPage)->withQueryString()
        )->response();
    }

    public function store(StoreBookRequest $request): JsonResponse
    {
        $data = $request->validated();
        $guard = app(FileGuard::class);
        $media = app(MediaStorage::class);
        $storedCover = null;
        $storedFile = null;

        // Las portadas son públicas; los archivos de lectura permanecen privados.
        if ($request->hasFile('cover')) {
            $ext = $guard->validateImage($request->file('cover'), 'cover');
            $path = 'covers/'.Str::random(40).'.'.$ext;
            $media->storeUploaded($request->file('cover'), $path, cover: true);
            $coverUrl = $media->coverUrl($path);
            if (! $coverUrl) {
                $media->deleteCover($path);
                abort(503, 'No se pudo publicar la portada en el almacenamiento de medios.');
            }
            $storedCover = $path;
            $data['cover_path'] = $path;
            $data['cover_url'] = $coverUrl;
        }

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $ext = $guard->validateWork($file, 'file');
            $path = 'books/'.Str::random(40).'.'.$ext;
            $disk = $media->storeUploaded($file, $path);
            $storedFile = $path;
            $data['file_path'] = $path;
            $data['file_url'] = $disk === 'public' ? Storage::disk('public')->url($path) : null;
            $data['file_size'] = $file->getSize();
        }

        $categoryIds = $data['category_ids'] ?? [];
        unset($data['category_ids'], $data['cover'], $data['file']);

        try {
            $book = Book::create($data);
        } catch (\Throwable $e) {
            if ($storedCover) $media->deleteCover($storedCover);
            if ($storedFile) $media->deletePrivate($storedFile);
            throw $e;
        }
        if (! empty($categoryIds)) {
            $book->syncCategoriesAndReindex($categoryIds);
        }

        $book->load(['author', 'categories']);
        return (new BookResource($book))->response()->setStatusCode(201);
    }

    public function update(UpdateBookRequest $request, Book $book): JsonResponse
    {
        $data = $request->validated();
        $guard = app(FileGuard::class);
        $media = app(MediaStorage::class);
        $previousCover = null;
        $previousFile = null;
        $storedCover = null;
        $storedFile = null;

        if ($request->hasFile('cover')) {
            $ext = $guard->validateImage($request->file('cover'), 'cover');
            $path = 'covers/'.Str::random(40).'.'.$ext;
            $media->storeUploaded($request->file('cover'), $path, cover: true);
            $coverUrl = $media->coverUrl($path);
            if (! $coverUrl) {
                $media->deleteCover($path);
                abort(503, 'No se pudo publicar la portada en el almacenamiento de medios.');
            }
            $previousCover = $book->cover_path;
            $storedCover = $path;
            $data['cover_path'] = $path;
            $data['cover_url'] = $coverUrl;
        }

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $ext = $guard->validateWork($file, 'file');
            $path = 'books/'.Str::random(40).'.'.$ext;
            $disk = $media->storeUploaded($file, $path);
            $previousFile = $book->file_path;
            $storedFile = $path;
            $data['file_path'] = $path;
            $data['file_url'] = $disk === 'public' ? Storage::disk('public')->url($path) : null;
            $data['file_size'] = $file->getSize();
        }

        $categoryIds = $data['category_ids'] ?? null;
        unset($data['category_ids'], $data['cover'], $data['file']);

        try {
            $book->update($data);
        } catch (\Throwable $e) {
            if ($storedCover) $media->deleteCover($storedCover);
            if ($storedFile) $media->deletePrivate($storedFile);
            throw $e;
        }
        if ($categoryIds !== null) {
            $book->syncCategoriesAndReindex($categoryIds);
        }

        if ($previousCover && $previousCover !== $storedCover) {
            $media->deleteCover($previousCover);
        }
        if ($previousFile && $previousFile !== $storedFile) {
            $media->deletePrivate($previousFile);
        }

        $book->load(['author', 'categories']);
        return (new BookResource($book))->response();
    }

    public function destroy(Book $book): JsonResponse
    {
        // Soft delete por defecto. Si quieres hard-delete con archivos, descomenta:
        // if ($book->cover_path) Storage::disk('r2_covers')->delete($book->cover_path);
        // if ($book->file_path)  Storage::disk('r2_books')->delete($book->file_path);

        $book->delete();
        return response()->json(['message' => 'Libro eliminado correctamente.']);
    }
}
