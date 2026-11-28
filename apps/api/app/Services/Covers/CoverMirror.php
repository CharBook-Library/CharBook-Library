<?php

namespace App\Services\Covers;

use App\Models\Book;
use App\Services\FileGuard;
use App\Services\MediaStorage;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CoverMirror
{
    public const DIR = 'covers/mirror';

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const MIN_SIDE = 40;

    private const MAX_REDIRECTS = 4;

    private const HOSTS = [
        'covers.openlibrary.org',
        'archive.org',
        'books.google.com',
        'www.gutenberg.org',
        'gutenberg.org',
        'gutenberg.pglaf.org',
    ];

    private const ARCHIVE_NODE = '/^ia\d{3,7}\.us\.archive\.org$/';

    private const GUTENBERG_HOSTS = ['www.gutenberg.org', 'gutenberg.org'];

    private const GUTENBERG_MIRROR = 'gutenberg.pglaf.org';

    public function __construct(
        private readonly FileGuard $guard,
        private readonly MediaStorage $mediaStorage,
    ) {}

    public static function isMirrorOf(?string $path, ?string $url): bool
    {
        if (! $path || ! $url || ! str_starts_with($path, self::DIR.'/')) {
            return false;
        }

        return str_starts_with(basename($path), sha1($url).'.');
    }

    public function needsMirror(Book $book): bool
    {
        $url = (string) $book->cover_url;
        $path = (string) $book->cover_path;

        if (! preg_match('#^https?://#i', $url)) {
            return false;
        }
        if (self::isMirrorOf($path, $url)) {
            return false;
        }
        if ($path !== '' && ! str_starts_with($path, self::DIR.'/')) {
            return false;
        }

        return $this->isAllowed($url);
    }

    public function isAllowed(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? null) !== 'https'
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        return in_array($host, self::HOSTS, true) || preg_match(self::ARCHIVE_NODE, $host) === 1;
    }

    public function mirror(Book $book): string
    {
        $url = (string) $book->cover_url;
        if (! $this->needsMirror($book)) {
            throw new RuntimeException('La portada no necesita copia o su origen no está permitido.');
        }

        $binary = $this->downloadWithFallback($url);
        [$bytes, $ext] = $this->validate($binary);

        $path = self::DIR.'/'.sha1($url).'.'.$ext;
        $this->mediaStorage->put($path, $bytes, cover: true);

        $updated = DB::table('books')
            ->where('id', $book->id)
            ->where('cover_url', $url)
            ->update(['cover_path' => $path]);

        if ($updated === 0) {
            $this->mediaStorage->deleteCover($path);
            throw new RuntimeException('La portada cambió mientras se copiaba.');
        }

        $previous = (string) $book->cover_path;
        if ($previous !== '' && $previous !== $path && str_starts_with($previous, self::DIR.'/')) {
            $this->mediaStorage->deleteCover($previous);
        }

        $book->setAttribute('cover_path', $path);
        $book->syncOriginalAttribute('cover_path');

        return $path;
    }

    private function downloadWithFallback(string $url): string
    {
        try {
            return $this->download($url);
        } catch (RuntimeException $e) {
            $mirror = $this->gutenbergMirror($url);
            if ($mirror === null) {
                throw $e;
            }

            return $this->download($mirror);
        }
    }

    private function gutenbergMirror(string $url): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if (! in_array($host, self::GUTENBERG_HOSTS, true) || ! str_starts_with($path, '/cache/epub/')) {
            return null;
        }

        return 'https://'.self::GUTENBERG_MIRROR.$path;
    }

    private function download(string $url): string
    {
        $current = $url;

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            if (! $this->isAllowed($current)) {
                throw new RuntimeException('Origen de la portada no permitido.');
            }

            try {
                $response = Http::connectTimeout(6)
                    ->timeout(20)
                    ->withUserAgent('CharBookLibrary/1.0')
                    ->accept('image/*')
                    ->withOptions([
                        'allow_redirects' => false,
                        'progress' => static function (float $total, float $downloaded): void {
                            if ($total > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                                throw new RuntimeException('La portada es demasiado grande.');
                            }
                        },
                    ])
                    ->get($current);
            } catch (\Throwable $e) {
                throw new RuntimeException('No se pudo descargar la portada.', previous: $e);
            }

            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $location = $response->header('Location');
                if (! is_string($location) || $location === '' || $redirects === self::MAX_REDIRECTS) {
                    throw new RuntimeException('Redirección inválida al descargar la portada.');
                }
                $current = (string) UriResolver::resolve(new Uri($current), new Uri($location));

                continue;
            }

            if (! $response->successful()) {
                throw new RuntimeException('El origen de la portada respondió '.$response->status().'.');
            }

            $body = $response->body();
            if ($body === '' || strlen($body) > self::MAX_BYTES) {
                throw new RuntimeException('La portada está vacía o es demasiado grande.');
            }

            return $body;
        }

        throw new RuntimeException('No se pudo descargar la portada.');
    }

    /** @return array{0:string,1:string} */
    private function validate(string $binary): array
    {
        $info = @getimagesizefromstring($binary);
        $mime = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpeg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };
        if ($mime === null) {
            throw new RuntimeException('El origen no devolvió una imagen JPG, PNG o WebP.');
        }
        if (($info[0] ?? 0) < self::MIN_SIDE || ($info[1] ?? 0) < self::MIN_SIDE) {
            throw new RuntimeException('El origen devolvió una imagen de relleno, no una portada.');
        }

        try {
            return $this->guard->validateImageDataUrl('data:image/'.$mime.';base64,'.base64_encode($binary), 'cover');
        } catch (\Throwable $e) {
            throw new RuntimeException('La imagen de la portada no es válida.', previous: $e);
        }
    }
}
