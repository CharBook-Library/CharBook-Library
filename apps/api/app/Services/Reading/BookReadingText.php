<?php

namespace App\Services\Reading;

use App\Models\Book;
use App\Services\BookAccessPolicy;
use App\Services\FileGuard;
use App\Services\Import\EpubChapterParser;
use App\Services\RemoteFileFetcher;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class BookReadingText
{
    private const CACHE_DIR = 'reading-text';

    private const CACHE_VERSION = 'v4';

    private const TITLE_MAX = 160;

    public function __construct(
        private readonly BookAccessPolicy $policy,
        private readonly FileGuard $fileGuard,
        private readonly RemoteFileFetcher $remoteFiles,
        private readonly EpubChapterParser $parser,
    ) {}

    public static function supports(Book $book): bool
    {
        return in_array($book->file_type, ['epub', 'both'], true) && ($book->file_path || $book->file_url);
    }

    /** @return list<array{index:int, part:int, title:string, text:string}> */
    public function sections(Book $book): array
    {
        $cacheFile = $this->cacheFile($book);
        $disk = Storage::disk('local');

        if ($disk->exists($cacheFile)) {
            $cached = json_decode((string) $disk->get($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $sections = array_map(fn (array $s) => [
            'index' => (int) $s['index'],
            'part' => (int) $s['part'],
            'title' => mb_substr($s['title'], 0, self::TITLE_MAX),
            'text' => $s['text'],
        ], $this->withEpub($book, fn (string $path) => $this->parser->readingSections($path)));

        foreach ($disk->files(self::CACHE_DIR) as $old) {
            if (str_starts_with(basename($old), $book->id.'-')) {
                $disk->delete($old);
            }
        }
        $disk->put($cacheFile, json_encode($sections, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $sections;
    }

    private function fingerprint(Book $book): string
    {
        $resolved = $this->policy->resolveBookFile($book);
        if ($resolved['exists'] && $resolved['fingerprint'] !== '') {
            return hash('sha256', 'file|'.$resolved['fingerprint']);
        }

        return hash('sha256', 'url|'.$book->file_url.'|'.$book->file_size);
    }

    public function isPrepared(Book $book): bool
    {
        return Storage::disk('local')->exists($this->cacheFile($book));
    }

    private function cacheFile(Book $book): string
    {
        return self::CACHE_DIR.'/'.$book->id.'-'.self::CACHE_VERSION.'-'.$this->fingerprint($book).'.json';
    }

    /** @return array{path:string, content_type:?string} */
    private function fetchRemoteEpub(string $url, ?int $maxBytes): array
    {
        $light = self::lightGutenbergUrl($url);
        if ($light !== null) {
            try {
                return $this->remoteFiles->fetch($light, $maxBytes);
            } catch (\InvalidArgumentException|RuntimeException) {
            }
        }

        try {
            return $this->remoteFiles->fetch($url, $maxBytes);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('El origen del archivo de esta obra no está permitido.');
        } catch (RuntimeException $e) {
            report($e);

            throw new RuntimeException('No se pudo descargar el archivo de esta obra. Inténtalo más tarde.');
        }
    }

    private static function lightGutenbergUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($host, ['www.gutenberg.org', 'gutenberg.org'], true)
            || ! preg_match('#^/cache/epub/(\d+)/pg\1-images\.epub$#', (string) ($parts['path'] ?? ''), $match)) {
            return null;
        }

        return 'https://'.$host.'/cache/epub/'.$match[1].'/pg'.$match[1].'.epub';
    }

    private function withEpub(Book $book, callable $read): array
    {
        $resolved = $this->policy->resolveBookFile($book);
        $maxBytes = FileGuard::WORK_MAX_BYTES_BY_EXT['epub'] ?? null;
        $temporary = null;

        try {
            if ($resolved['exists'] && $resolved['disk'] === 'public') {
                $path = Storage::disk('public')->path($resolved['path']);
            } elseif ($resolved['exists']) {
                $source = Storage::disk($resolved['disk']);
                if ($maxBytes !== null && $source->size($resolved['path']) > $maxBytes) {
                    throw new RuntimeException('El archivo de esta obra es demasiado grande para leerse en la app.');
                }
                $temporary = tempnam(sys_get_temp_dir(), 'cbk-read-');
                $stream = $source->readStream($resolved['path']);
                try {
                    file_put_contents($temporary, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $path = $temporary;
            } elseif ($book->file_url) {
                $remote = $this->fetchRemoteEpub((string) $book->file_url, $maxBytes);
                $temporary = $remote['path'];
                $path = $temporary;
            } else {
                throw new RuntimeException('El archivo de esta obra no está disponible.');
            }

            $this->fileGuard->assertSafeEpubArchive($path);

            return $read($path);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            throw new RuntimeException('No se pudo leer el archivo de esta obra.', previous: $e);
        } finally {
            if ($temporary && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
