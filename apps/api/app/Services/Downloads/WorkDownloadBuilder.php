<?php

namespace App\Services\Downloads;

use App\Models\Book;
use App\Models\Chapter;
use App\Models\User;
use App\Models\WorkDownload;
use App\Services\AccountStatusService;
use App\Services\BookAccessPolicy;
use App\Services\Entitlements;
use App\Services\Export\BookEpubExporter;
use App\Services\Export\BookPdfExporter;
use App\Services\FileGuard;
use App\Services\Import\ImportManager;
use App\Services\Reading\ChapterText;
use App\Services\RemoteFileFetcher;
use Illuminate\Support\Facades\Storage;

class WorkDownloadBuilder
{
    public function __construct(
        private readonly WorkDownloads $downloads,
        private readonly BookAccessPolicy $policy,
        private readonly ChapterText $chapterText,
        private readonly RemoteFileFetcher $remoteFiles,
        private readonly FileGuard $fileGuard,
        private readonly ImportManager $importer,
        private readonly BookPdfExporter $pdfExporter,
        private readonly BookEpubExporter $epubExporter,
        private readonly AccountStatusService $accountStatus,
    ) {}

    public function build(WorkDownload $download): void
    {
        $download->loadMissing(['book', 'user']);
        $book = $download->book;
        $user = $download->user;

        if (! $book || ! $user || $this->accountStatus->blockedResponse($user) !== null) {
            $download->markFailed('Esta descarga ya no está disponible.');

            return;
        }
        if (! Entitlements::can($user, 'downloads')) {
            $download->markFailed('Las descargas son exclusivas de Premium Plus.');

            return;
        }

        try {
            $source = $this->downloads->eligibleSource($user, $book, $download->format);
        } catch (DownloadRejected $e) {
            $download->markFailed($e->getMessage());

            return;
        }

        $output = tempnam(sys_get_temp_dir(), 'cbk-dl-');

        try {
            if ($source['kind'] === 'file' && $source['ext'] === 'pdf') {
                $this->copyOriginalPdf($book, $output);
            } else {
                $sections = $source['kind'] === 'chapters'
                    ? $this->chapterSections($book, $source['chapter_ids'])
                    : $this->fileSections($book, $source['ext']);

                if ($sections === []) {
                    $download->markFailed('Esta obra no tiene texto que se pueda descargar.');

                    return;
                }

                $chars = array_sum(array_map(fn (array $s) => mb_strlen($s['body']) + mb_strlen($s['title']), $sections));
                if ($chars > (int) config('downloads.max_chars')) {
                    $download->markFailed('La obra es demasiado extensa para descargarse en un solo archivo.');

                    return;
                }

                $this->render($download, $user, $book, $sections, $output);
            }

            $path = 'downloads/'.$download->code.'.'.$download->format;
            $disk = Storage::disk(config('downloads.disk'));
            $stream = fopen($output, 'rb');
            try {
                $disk->writeStream($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $download->forceFill([
                'status' => WorkDownload::STATUS_READY,
                'path' => $path,
                'size' => filesize($output) ?: null,
                'error' => null,
                'ready_at' => now(),
                'expires_at' => now()->addHours((int) config('downloads.file_ttl_hours')),
            ])->save();
        } catch (DownloadRejected $e) {
            $download->markFailed($e->getMessage());
        } finally {
            if (is_file($output)) {
                @unlink($output);
            }
        }
    }

    /**
     * @param  list<array{title: string, body: string}>  $sections
     */
    private function render(WorkDownload $download, User $user, Book $book, array $sections, string $output): void
    {
        $mark = DownloadMark::for($user, $download);

        if ($download->format === 'pdf') {
            $this->pdfExporter->render($book, $sections, $mark, $output);

            return;
        }

        $book->loadMissing(['author', 'creator']);
        $author = $book->creator->name ?? $book->author->name ?? 'CharBook Library';
        $chapters = collect($sections)->values()->map(function (array $s, int $i) {
            $chapter = new Chapter;
            $chapter->forceFill(['title' => $s['title'], 'body' => $s['body'], 'number' => $i + 1]);

            return $chapter;
        });

        file_put_contents($output, $this->epubExporter->build(
            $book,
            $chapters,
            'CharBook Library · '.$mark->line(),
            $this->pdfExporter->rightsNotice($book, $author),
        ));
    }

    /**
     * @param  list<int>  $chapterIds
     * @return list<array{title: string, body: string}>
     */
    private function chapterSections(Book $book, array $chapterIds): array
    {
        $chapters = $book->chapters()
            ->whereIn('id', $chapterIds)
            ->where('is_published', true)
            ->orderBy('position')
            ->get();

        $sections = [];
        foreach ($chapters as $chapter) {
            $body = trim((string) $this->chapterText->readable($chapter));
            if ($body === '') {
                continue;
            }
            $title = trim((string) $chapter->title);
            $sections[] = ['title' => $title !== '' ? $title : 'Capítulo '.$chapter->number, 'body' => $body];
        }

        return $sections;
    }

    /**
     * @return list<array{title: string, body: string}>
     */
    public function fileSections(Book $book, string $ext): array
    {
        return $this->withLocalFile($book, $ext, function (string $path) use ($ext) {
            if ($ext === 'epub') {
                $this->fileGuard->assertSafeEpubArchive($path);
            } elseif ($ext === 'docx') {
                $this->fileGuard->assertSafeArchive($path);
            }

            $sections = [];
            foreach ($this->importer->parse($path, $ext) as $parsed) {
                $body = trim($parsed->body);
                if ($body !== '') {
                    $sections[] = ['title' => trim($parsed->title), 'body' => $body];
                }
            }

            return $sections;
        });
    }

    private function copyOriginalPdf(Book $book, string $output): void
    {
        $this->withLocalFile($book, 'pdf', function (string $path) use ($output) {
            $handle = fopen($path, 'rb');
            $magic = $handle ? fread($handle, 5) : '';
            if ($handle) {
                fclose($handle);
            }
            if ($magic !== '%PDF-') {
                throw new DownloadRejected('invalid_file', 422, 'El archivo de esta obra no es un PDF válido.');
            }
            if (! copy($path, $output)) {
                throw new \RuntimeException('No se pudo copiar el PDF original.');
            }
        });
    }

    private function withLocalFile(Book $book, string $ext, callable $callback): mixed
    {
        $resolved = $this->policy->resolveBookFile($book);
        $maxBytes = FileGuard::WORK_MAX_BYTES_BY_EXT[$ext] ?? null;
        $temporary = null;

        try {
            if ($resolved['exists'] && $resolved['disk'] === 'public') {
                $path = Storage::disk('public')->path($resolved['path']);
            } elseif ($resolved['exists']) {
                $disk = Storage::disk($resolved['disk']);
                if ($maxBytes !== null && $disk->size($resolved['path']) > $maxBytes) {
                    throw new DownloadRejected('file_too_large', 422, 'El archivo de esta obra es demasiado grande para descargarse.');
                }
                $temporary = tempnam(sys_get_temp_dir(), 'cbk-src-');
                $stream = $disk->readStream($resolved['path']);
                try {
                    file_put_contents($temporary, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $path = $temporary;
            } elseif ($book->file_url) {
                try {
                    $remote = $this->remoteFiles->fetch($book->file_url, $maxBytes);
                } catch (\InvalidArgumentException) {
                    throw new DownloadRejected('source_not_allowed', 422, 'El origen del archivo de esta obra no está permitido.');
                }
                $temporary = $remote['path'];
                $path = $temporary;
            } else {
                throw new DownloadRejected('nothing_to_download', 404, 'El archivo de esta obra no está disponible.');
            }

            return $callback($path);
        } finally {
            if ($temporary && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
