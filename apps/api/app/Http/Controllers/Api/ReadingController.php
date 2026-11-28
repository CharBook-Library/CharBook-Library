<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Chapter;
use App\Services\BookAccessPolicy;
use App\Services\FileGuard;
use App\Services\MediaStorage;
use App\Services\PlatformSettings;
use App\Services\Reading\ChapterText;
use App\Services\Reading\ComicPageUrl;
use App\Services\RemoteFileFetcher;
use App\Services\SignedMediaViewer;
use App\Services\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Endpoints públicos de lectura de obras.
 * Devuelven solo contenido publicado (is_published = true).
 * Los capítulos de pago se sirven solo si el espectador tiene derecho
 * (gratis / desbloqueado / suscripción) — si no, 402 con datos del paywall.
 */
class ReadingController extends Controller
{
    public function __construct(
        private readonly UnlockService $unlocks,
        private readonly RemoteFileFetcher $remoteFiles,
        private readonly ChapterText $chapterText,
        private readonly ComicPageUrl $comicPageUrls,
        private readonly BookAccessPolicy $bookAccess,
        private readonly SignedMediaViewer $signedViewer,
        private readonly MediaStorage $mediaStorage,
    ) {}

    /**
     * GET /api/books/{book:slug}/chapters
     * Lista capítulos publicados (sin body completo, solo metadata).
     */
    public function chapters(Book $book): JsonResponse
    {
        $this->assertPubliclyReadable($book);

        $chapters = $book->chapters()
            ->where('is_published', true)
            ->orderBy('position')
            ->get(['id', 'number', 'title', 'author_note', 'file_path', 'file_url', 'file_type', 'cover_path', 'cover_url', 'position', 'created_at']);

        return response()->json([
            'data' => $chapters->map(fn ($c) => [
                'id' => $c->id,
                'number' => (int) $c->number,
                'title' => $c->title,
                'has_body' => true,
                'has_file' => (bool) ($c->file_path || $c->file_url),
                'file_type' => $c->file_type,
                'cover_url' => $c->cover_link,
                'position' => (int) $c->position,
                'published_at' => $c->created_at?->toIso8601String(),
            ]),
        ]);
    }

    /**
     * GET /api/books/{book:slug}/chapters/{number}
     * Devuelve el contenido completo de un capítulo por su número.
     */
    public function chapter(Request $request, Book $book, int $number): JsonResponse
    {
        $this->assertPubliclyReadable($book);

        $chapter = $book->chapters()
            ->where('is_published', true)
            ->where('number', $number)
            ->first();

        if (! $chapter) {
            return response()->json(['message' => 'Capítulo no encontrado'], 404);
        }

        // ===== PAYWALL (server-side, nunca confiar en el cliente) =====
        $viewer = $request->user('sanctum');
        $access = $this->unlocks->chapterAccess($viewer, $book, $chapter);

        if (! $access['access']) {
            return response()->json([
                'message' => $access['reason'] === 'early_access'
                    ? 'Este capítulo está en acceso anticipado.'
                    : 'Este capítulo es de pago.',
                'paywall' => [
                    'reason' => $access['reason'],
                    'coin_price' => $access['price'],
                    'early_access' => $access['early_access'],
                    'packs' => data_get($book->monetization, 'packs', [3, 5, 10]),
                    'pack_discount_pct' => data_get($book->monetization, 'pack_discount_pct', new \stdClass),
                    'premium_unlock_discount_pct' => PlatformSettings::get('subs.premium_unlock_discount_pct'),
                    'options' => ['premium', 'premium_plus', 'coins', 'ad_reward'],
                ],
                'chapter' => [
                    'id' => $chapter->id,
                    'number' => (int) $chapter->number,
                    'title' => $chapter->title,
                ],
            ], 402);
        }

        if ($viewer && $access['reason'] === 'subscription') {
            $this->unlocks->recordSubscriptionRead($viewer, $book, $chapter, (int) $access['price']);
        }

        // Capítulos adyacentes para navegación
        $prev = $book->chapters()
            ->where('is_published', true)
            ->where('number', '<', $number)
            ->orderByDesc('number')
            ->first(['id', 'number', 'title']);

        $next = $book->chapters()
            ->where('is_published', true)
            ->where('number', '>', $number)
            ->orderBy('number')
            ->first(['id', 'number', 'title']);

        // Lectura inline sin descargas: si el capítulo trae un TXT/DOCX/EPUB
        // adjunto y aún no tiene texto, lo extraemos (y cacheamos) para que se
        // lea en la plataforma. El PDF/imagen lo renderiza el lector (pdf.js).
        $body = $this->readableBody($chapter);

        return response()->json([
            'data' => [
                'id' => $chapter->id,
                'number' => (int) $chapter->number,
                'title' => $chapter->title,
                'body' => $body,
                'author_note' => $chapter->author_note,
                // El PDF del capítulo se sirve por el file-proxy del API (streaming
                // server-side desde R2/public con CORS *), no la URL cruda de R2.
                'file_url' => ($chapter->file_path || $chapter->file_url)
                    ? URL::temporarySignedRoute(
                        'chapters.file-proxy',
                        now()->addMinutes(5),
                        ['chapter' => $chapter->id, 'viewer' => $viewer?->id ?? 0],
                    )
                    : null,
                'file_type' => $chapter->file_type,
                'file_size' => $chapter->file_size,
                // Páginas de cómic del capítulo (vacío en capítulos de texto/PDF).
                // Si trae páginas, el lector las muestra como webtoon continuo.
                'pages' => $chapter->comicPages()->get()->map(fn ($p) => [
                    'id' => $p->id,
                    'image_url' => $this->comicPageUrls->forViewer($p, $viewer),
                    'position' => (int) $p->position,
                    'width' => $p->width,
                    'height' => $p->height,
                ])->values(),
                'published_at' => $chapter->created_at?->toIso8601String(),
            ],
            'book' => [
                'id' => $book->id,
                'title' => $book->title,
                'slug' => $book->slug,
                'cover' => $book->cover,
                'work_format' => $book->work_format,
                'author_note_start' => $book->author_note_start,
                'author_note_end' => $book->author_note_end,
                'allow_ai_summaries' => $book->allow_ai_summaries !== false,
            ],
            'prev' => $prev ? ['number' => $prev->number, 'title' => $prev->title] : null,
            'next' => $next ? ['number' => $next->number, 'title' => $next->title] : null,
        ]);
    }

    /**
     * Devuelve el texto del capítulo para leer inline. Si no tiene `body` pero
     * trae un TXT/DOCX/EPUB adjunto, extrae el texto con los parsers del
     * importador y lo cachea en `body` (conversión perezosa de archivos
     * heredados → lectura en plataforma, sin descargas). El PDF/imagen NO se
     * convierte: lo muestra el lector con pdf.js.
     */
    private function readableBody(Chapter $chapter): ?string
    {
        return $this->chapterText->readable($chapter);
    }

    /**
     * GET /api/books/{book:slug}/pages
     * Páginas de cómic en orden (para el viewer).
     */
    public function pages(Request $request, Book $book): JsonResponse
    {
        $this->assertPubliclyReadable($book);
        $viewer = $request->user('sanctum');
        $this->bookAccess->assertFileAccess($viewer, $book);

        $pages = $book->comicPages()
            ->whereNull('chapter_id')
            ->orderBy('position')
            ->get(['id', 'image_url', 'image_path', 'position', 'width', 'height']);

        // Un cómic puede ser un PDF (se lee como webtoon con pdf.js en vez de
        // partirlo en imágenes, que el servidor no puede rasterizar). Se sirve a
        // través del file-proxy del API (streaming server-side desde R2/public con
        // CORS *), no la URL cruda de R2 — así el lector siempre puede cargarlo.
        $isPdf = strtolower((string) $book->file_type) === 'pdf'
            && ($book->file_path || $book->file_url);

        return response()->json([
            'data' => $pages->map(fn ($p) => [
                'id' => $p->id,
                'image_url' => $this->comicPageUrls->forViewer($p, $viewer),
                'position' => (int) $p->position,
                'width' => $p->width,
                'height' => $p->height,
            ]),
            'book' => [
                'id' => $book->id,
                'title' => $book->title,
                'slug' => $book->slug,
                'work_format' => $book->work_format,
                'file_type' => $book->file_type,
                'pdf_url' => $isPdf ? url("/api/books/{$book->slug}/file-proxy") : null,
            ],
        ]);
    }

    /**
     * GET /api/chapters/{chapter}/file-proxy
     * Sirve el archivo (PDF) de un capítulo con streaming server-side desde
     * public/R2 y CORS abierto, para que el lector lo muestre sin descargar.
     */
    public function chapterFileProxy(Request $request, Chapter $chapter)
    {
        $chapter->loadMissing('book');
        $book = $chapter->book;
        abort_unless((bool) $book, 404, 'Capítulo no disponible.');

        abort_unless($request->hasValidSignature(), 403, 'Usa la ruta segura para este capítulo.');
        $viewer = $this->signedViewer->resolve($request);
        $ownerOrStaff = $this->bookAccess->canBypassVisibility($viewer, $book);
        if (! $ownerOrStaff) {
            $this->assertPubliclyReadable($book);
            abort_unless($chapter->is_published, 404, 'Capítulo no disponible.');
            abort_unless(
                $this->unlocks->chapterAccess($viewer, $book, $chapter)['access'],
                403,
                'No tienes acceso a este capítulo.',
            );
        }

        $contentType = match (strtolower((string) $chapter->file_type)) {
            'pdf' => 'application/pdf',
            'epub' => 'application/epub+zip',
            'txt' => 'text/plain; charset=UTF-8',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
        $filename = "cap-{$chapter->number}." . ($chapter->file_type ?: 'bin');
        $headers = [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store',
        ];

        if ($chapter->file_path) {
            $disk = $this->mediaStorage->privateDiskFor($chapter->file_path);
            abort_unless($disk, 404, 'Archivo no disponible.');

            try {
                return Storage::disk($disk)->download($chapter->file_path, $filename, $headers);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('chapterFileProxy storage no disponible.', [
                    'chapter_id' => $chapter->id,
                    'exception' => $e::class,
                ]);
                abort(404, 'Archivo no disponible.');
            }
        }
        if ($chapter->file_url) {
            try {
                $remote = $this->remoteFiles->fetch(
                    $chapter->file_url,
                    FileGuard::WORK_MAX_BYTES_BY_EXT[strtolower((string) $chapter->file_type)] ?? null,
                );

                return response()
                    ->download($remote['path'], $filename, $headers)
                    ->deleteFileAfterSend(true);
            } catch (\InvalidArgumentException) {
                abort(403, 'El origen externo del archivo no está permitido.');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('chapterFileProxy externo no disponible.', [
                    'chapter_id' => $chapter->id,
                    'exception' => $e::class,
                ]);
            }
        }
        abort(404, 'Archivo no disponible.');
    }

    private function assertPubliclyReadable(Book $book): void
    {
        // Política canónica centralizada en el modelo (gemela de publiclyVisible).
        abort_if(! $book->isPubliclyReadable(), 404);
    }
}
