<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\WorkDownload;
use App\Services\AccountStatusService;
use App\Services\Downloads\DownloadRejected;
use App\Services\Downloads\WorkDownloads;
use App\Services\Entitlements;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkDownloadController extends Controller
{
    public function __construct(
        private readonly WorkDownloads $downloads,
        private readonly AccountStatusService $accountStatus,
    ) {}

    public function store(Request $request, Book $book): JsonResponse
    {
        $data = $request->validate([
            'format' => ['sometimes', 'string', Rule::in(WorkDownloads::FORMATS)],
        ]);

        try {
            $download = $this->downloads->request($request->user(), $book, $data['format'] ?? 'pdf');
        } catch (DownloadRejected $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'Ya estamos preparando esta descarga. Inténtalo de nuevo en unos segundos.',
                'reason' => 'busy',
            ], 429);
        }

        return $this->present($download);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $download = WorkDownload::where('code', $code)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return $this->present($download);
    }

    public function file(Request $request, string $code): StreamedResponse
    {
        $download = WorkDownload::with(['book', 'user'])->where('code', $code)->first();

        abort_unless($download && (int) $download->user_id === (int) $request->query('u'), 404);
        abort_unless($download->isReady(), 410, 'Este enlace de descarga ya no está disponible.');

        $book = $download->book;
        $user = $download->user;

        abort_unless($book && $user && $book->isPubliclyReadable() && $book->allow_download, 404);
        abort_if($this->accountStatus->blockedResponse($user) !== null, 403, 'Tu cuenta no puede descargar obras ahora mismo.');
        abort_unless(Entitlements::can($user, 'downloads'), 403, 'Las descargas son exclusivas de Premium Plus.');

        if (! $this->downloads->isCurrent($download)) {
            $this->downloads->expire($download);
            abort(410, 'La obra cambió desde que se preparó esta copia. Vuelve a solicitar la descarga.');
        }

        if ($download->download_count === 0) {
            $book->increment('downloads_count');
        }
        $download->forceFill([
            'download_count' => $download->download_count + 1,
            'last_downloaded_at' => now(),
        ])->save();

        return Storage::disk(config('downloads.disk'))->download($download->path, $download->filename(), [
            'Content-Type' => $download->format === 'pdf' ? 'application/pdf' : 'application/epub+zip',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function present(WorkDownload $download): JsonResponse
    {
        $ready = $download->isReady();
        if ($ready && ! $this->downloads->isCurrent($download)) {
            $this->downloads->expire($download);
            $ready = false;
        }
        $status = $download->status === WorkDownload::STATUS_READY && ! $ready
            ? WorkDownload::STATUS_EXPIRED
            : $download->status;

        $data = [
            'code' => $download->code,
            'format' => $download->format,
            'status' => $status,
            'message' => $status === WorkDownload::STATUS_FAILED ? $download->error : null,
            'download_url' => null,
            'filename' => null,
            'size' => null,
        ];

        if ($ready) {
            $data['download_url'] = URL::temporarySignedRoute(
                'downloads.file',
                now()->addMinutes((int) config('downloads.link_ttl_minutes')),
                ['code' => $download->code, 'u' => $download->user_id],
            );
            $data['filename'] = $download->filename();
            $data['size'] = $download->size;
        }

        return response()->json(['data' => $data], $status === WorkDownload::STATUS_PENDING ? 202 : 200);
    }
}
