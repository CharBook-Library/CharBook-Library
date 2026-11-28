<?php

namespace App\Services\Downloads;

use App\Jobs\GenerateWorkDownload;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\User;
use App\Models\WorkDownload;
use App\Services\BookAccessPolicy;
use App\Services\Reading\ChapterText;
use App\Services\UnlockService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class WorkDownloads
{
    public const FORMATS = ['pdf', 'epub'];

    public const RENDER_VERSION = 1;

    public const FILE_EXTENSIONS = ['pdf', 'epub', 'docx', 'txt'];

    public function __construct(
        private readonly UnlockService $unlocks,
        private readonly BookAccessPolicy $policy,
        private readonly ChapterText $chapterText,
    ) {}

    public function request(User $user, Book $book, string $format): WorkDownload
    {
        $source = $this->eligibleSource($user, $book, $format);
        $fingerprint = $this->fingerprint($user, $book, $format, $source);

        return Cache::lock("work-download-request:{$user->id}:{$book->id}", 15)->block(10, function () use ($user, $book, $format, $fingerprint) {
            $existing = WorkDownload::where('user_id', $user->id)
                ->where('book_id', $book->id)
                ->where('format', $format)
                ->where('fingerprint', $fingerprint)
                ->latest('id')
                ->first();

            if ($existing && $this->reusable($existing)) {
                return $existing;
            }

            $used = WorkDownload::where('user_id', $user->id)
                ->where('created_at', '>=', now()->subDay())
                ->count();
            if ($used >= (int) config('downloads.daily_per_user')) {
                throw new DownloadRejected('daily_limit', 429, 'Alcanzaste el límite de descargas por hoy. Inténtalo de nuevo mañana.');
            }

            $download = WorkDownload::create([
                'code' => WorkDownload::newCode(),
                'user_id' => $user->id,
                'book_id' => $book->id,
                'format' => $format,
                'fingerprint' => $fingerprint,
                'status' => WorkDownload::STATUS_PENDING,
            ]);

            try {
                GenerateWorkDownload::dispatch($download->id);
            } catch (\Throwable $e) {
                report($e);
                $download->refresh();
                if ($download->status === WorkDownload::STATUS_PENDING) {
                    $download->markFailed('No se pudo preparar la descarga. Inténtalo de nuevo en un momento.');
                }
            }

            return $download->refresh();
        });
    }

    /**
     * @return array{kind: 'chapters', chapter_ids: list<int>, identity: string}|array{kind: 'file', ext: string, identity: string}
     */
    public function eligibleSource(User $user, Book $book, string $format): array
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new DownloadRejected('invalid_format', 422, 'Formato de descarga no válido.');
        }
        if (! $book->isPubliclyReadable()) {
            throw new DownloadRejected('not_found', 404, 'Esta obra no está disponible.');
        }
        if (! $book->allow_download) {
            throw new DownloadRejected('download_not_allowed', 403, 'El autor no permite descargar esta obra.');
        }
        if ($book->work_format === 'comic') {
            throw new DownloadRejected('format_not_supported', 422, 'Los cómics todavía no se pueden descargar.');
        }

        $source = $this->source($user, $book);
        if ($source === null) {
            throw new DownloadRejected('nothing_to_download', 404, 'No hay contenido descargable disponible para esta obra.');
        }
        if ($format === 'epub' && $source['kind'] === 'file' && $source['ext'] === 'pdf') {
            throw new DownloadRejected('format_unavailable', 422, 'Esta obra solo se puede descargar en PDF.');
        }

        return $source;
    }

    public function availableFormats(Book $book): array
    {
        if (! $book->allow_download || $book->work_format === 'comic' || ! $book->isPubliclyReadable()) {
            return [];
        }

        if ($this->hasReadableChapters($book)) {
            return self::FORMATS;
        }

        if (! $book->file_path && ! $book->file_url) {
            return [];
        }

        $fileAllowed = $this->unlocks->isBookFileTrulyPublic($book)
            || ($book->in_unlimited_catalog && ! $this->unlocks->hasUnpublishedChapters($book));
        $ext = $fileAllowed ? $this->fileExtension($book) : null;

        if ($ext === null) {
            return [];
        }

        return $ext === 'pdf' ? ['pdf'] : self::FORMATS;
    }

    public function isCurrent(WorkDownload $download): bool
    {
        $download->loadMissing(['book', 'user']);
        if (! $download->book || ! $download->user) {
            return false;
        }

        try {
            $source = $this->eligibleSource($download->user, $download->book, $download->format);
        } catch (DownloadRejected) {
            return false;
        }

        return hash_equals(
            (string) $download->fingerprint,
            $this->fingerprint($download->user, $download->book, $download->format, $source),
        );
    }

    public function expire(WorkDownload $download): void
    {
        if ($download->path) {
            Storage::disk(config('downloads.disk'))->delete($download->path);
        }

        $download->forceFill(['status' => WorkDownload::STATUS_EXPIRED, 'path' => null])->save();
    }

    private function hasReadableChapters(Book $book): bool
    {
        return $book->chapters()
            ->where('is_published', true)
            ->where(function ($query) {
                $query->whereRaw("trim(coalesce(body, '')) <> ''")
                    ->orWhere(function ($file) {
                        $file->whereIn(DB::raw('lower(file_type)'), ChapterText::TEXT_FILE_TYPES)
                            ->where(fn ($path) => $path->where('file_path', '<>', '')->orWhere('file_url', '<>', ''));
                    });
            })
            ->exists();
    }

    private function source(User $user, Book $book): ?array
    {
        if ($book->isPaidWork()
            && (int) $book->creator_id !== (int) $user->id
            && ! $this->unlocks->hasWorkPurchase($user, $book)) {
            return null;
        }

        $chapters = $book->chapters()
            ->where('is_published', true)
            ->orderBy('position')
            ->get();

        if ($chapters->isNotEmpty()) {
            $readable = $chapters
                ->filter(fn (Chapter $c) => $this->chapterText->hasReadableSource($c)
                    && $this->unlocks->chapterAccess($user, $book, $c)['access'])
                ->values();

            if ($readable->isNotEmpty()) {
                return [
                    'kind' => 'chapters',
                    'chapter_ids' => $readable->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    'identity' => 'chapters|'.$readable
                        ->map(fn (Chapter $c) => $c->id.':'.$c->updated_at?->getTimestamp())
                        ->implode(','),
                ];
            }
        }

        $resolved = $this->policy->resolveBookFile($book);
        if (! $resolved['exists'] && ! $book->file_url) {
            return null;
        }
        if (! $this->unlocks->canAccessFullBookFile($user, $book)) {
            return null;
        }

        $ext = $this->fileExtension($book);
        if (! in_array($ext, self::FILE_EXTENSIONS, true)) {
            return null;
        }

        return [
            'kind' => 'file',
            'ext' => $ext,
            'identity' => $resolved['exists']
                ? 'file|'.$resolved['fingerprint']
                : 'url|'.$book->file_url.'|'.$book->file_size,
        ];
    }

    public function fileExtension(Book $book): ?string
    {
        $path = $book->file_path ?: (string) parse_url((string) $book->file_url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, self::FILE_EXTENSIONS, true)) {
            return $ext;
        }

        $declared = strtolower((string) $book->file_type);

        return in_array($declared, ['pdf', 'epub'], true) ? $declared : null;
    }

    public function fingerprint(User $user, Book $book, string $format, array $source): string
    {
        $book->loadMissing(['author', 'creator']);

        return hash('sha256', implode('|', [
            self::RENDER_VERSION,
            $format,
            $user->id,
            $book->id,
            $book->title,
            $book->author?->name,
            $book->creator?->name,
            $book->is_original ? 1 : 0,
            $source['identity'],
        ]));
    }

    private function reusable(WorkDownload $download): bool
    {
        return match ($download->status) {
            WorkDownload::STATUS_READY => $download->isReady(),
            WorkDownload::STATUS_PENDING => $download->updated_at?->gt(now()->subSeconds((int) config('downloads.pending_timeout_seconds'))) ?? false,
            WorkDownload::STATUS_FAILED => $download->updated_at?->gt(now()->subSeconds((int) config('downloads.retry_failed_after_seconds'))) ?? false,
            default => false,
        };
    }
}
