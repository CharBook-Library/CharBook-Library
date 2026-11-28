<?php

namespace App\Services\Reading;

use App\Models\Chapter;
use App\Services\FileGuard;
use App\Services\Import\ImportManager;
use App\Services\RemoteFileFetcher;
use Illuminate\Support\Facades\Storage;

class ChapterText
{
    public const TEXT_FILE_TYPES = ['txt', 'docx', 'epub'];

    public function __construct(
        private readonly RemoteFileFetcher $remoteFiles,
        private readonly FileGuard $fileGuard,
        private readonly \App\Services\MediaStorage $mediaStorage,
    ) {}

    public function hasReadableSource(Chapter $chapter): bool
    {
        if ($chapter->body !== null && trim($chapter->body) !== '') {
            return true;
        }

        return in_array(strtolower((string) $chapter->file_type), self::TEXT_FILE_TYPES, true)
            && ($chapter->file_path || $chapter->file_url);
    }

    public function readable(Chapter $chapter): ?string
    {
        if ($chapter->body !== null && trim($chapter->body) !== '') {
            return $chapter->body;
        }

        $ext = strtolower((string) $chapter->file_type);
        if (! in_array($ext, self::TEXT_FILE_TYPES, true)) {
            return $chapter->body;
        }

        $absPath = null;
        $tmp = null;
        if ($chapter->file_path && ($disk = $this->mediaStorage->privateDiskFor($chapter->file_path))) {
            if ($disk === 'public') {
                $absPath = Storage::disk('public')->path($chapter->file_path);
            } else {
                $maxBytes = FileGuard::WORK_MAX_BYTES_BY_EXT[$ext] ?? null;
                try {
                    $storage = Storage::disk($disk);
                    if ($maxBytes === null || $storage->size($chapter->file_path) > $maxBytes) {
                        return $chapter->body;
                    }

                    $stream = $storage->readStream($chapter->file_path);
                    if (! is_resource($stream)) {
                        return $chapter->body;
                    }

                    $tmp = tempnam(sys_get_temp_dir(), 'charbook-chapter-') ?: null;
                    if (! $tmp) {
                        fclose($stream);
                        return $chapter->body;
                    }

                    $output = fopen($tmp, 'wb');
                    if (! is_resource($output)) {
                        fclose($stream);
                        @unlink($tmp);
                        $tmp = null;
                        return $chapter->body;
                    }

                    $copied = stream_copy_to_stream($stream, $output, $maxBytes + 1);
                    fclose($stream);
                    fclose($output);
                    if (! is_int($copied) || $copied > $maxBytes) {
                        @unlink($tmp);
                        $tmp = null;
                        return $chapter->body;
                    }
                    $absPath = $tmp;
                } catch (\Throwable) {
                    if ($tmp && is_file($tmp)) {
                        @unlink($tmp);
                    }
                    return $chapter->body;
                }
            }
        } elseif ($chapter->file_url) {
            try {
                $remote = $this->remoteFiles->fetch(
                    $chapter->file_url,
                    FileGuard::WORK_MAX_BYTES_BY_EXT[$ext] ?? null,
                );
                $tmp = $remote['path'];
                $absPath = $tmp;
            } catch (\Throwable) {
                return $chapter->body;
            }
        }
        if (! $absPath) {
            return $chapter->body;
        }

        try {
            if ($ext === 'epub') {
                $this->fileGuard->assertSafeEpubArchive($absPath);
            } elseif ($ext === 'docx') {
                $this->fileGuard->assertSafeArchive($absPath);
            }

            $parsed = app(ImportManager::class)->parse($absPath, $ext);
        } catch (\Throwable $e) {
            report($e);
            $parsed = [];
        } finally {
            if ($tmp && is_file($tmp)) {
                @unlink($tmp);
            }
        }

        if (empty($parsed)) {
            return $chapter->body;
        }

        $parts = [];
        foreach ($parsed as $pc) {
            if (trim($pc->title) !== '') {
                $parts[] = trim($pc->title);
            }
            if (trim($pc->body) !== '') {
                $parts[] = trim($pc->body);
            }
        }
        $body = trim(implode("\n\n", $parts));
        if ($body === '') {
            return $chapter->body;
        }

        Chapter::withoutTimestamps(fn () => $chapter->update(['body' => $body]));

        return $body;
    }
}
