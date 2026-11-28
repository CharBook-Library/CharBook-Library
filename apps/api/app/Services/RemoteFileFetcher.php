<?php

namespace App\Services;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Downloads allowlisted public book files without exposing an SSRF primitive. */
class RemoteFileFetcher
{
    private const MAX_REDIRECTS = 3;

    private const COPY_DIR = 'remote-files';

    public function isAllowed(string $url): bool
    {
        return $this->isAllowedFor($url, config('security.remote_file_hosts', []));
    }

    /** @return array{path:string, content_type:?string} */
    public function fetch(string $url, ?int $requestedMaxBytes = null): array
    {
        if (! $this->isAllowed($url)) {
            throw new \InvalidArgumentException('Remote file origin is not allowed.');
        }

        $configuredMax = max(1, (int) config('security.remote_file_max_bytes'));
        $maxBytes = $requestedMaxBytes === null
            ? $configuredMax
            : min($configuredMax, max(1, $requestedMaxBytes));

        try {
            $remote = $this->download($url, $maxBytes, []);
        } catch (RuntimeException $failure) {
            $remote = $this->downloadFromMirror($url, $maxBytes);

            if ($remote === null) {
                return $this->storedCopy($url, $maxBytes) ?? throw $failure;
            }
        }

        $this->keepCopy($url, $remote);

        return $remote;
    }

    /** @param list<string> $hosts */
    private function isAllowedFor(string $url, array $hosts): bool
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
            || isset($parts['fragment'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        return in_array($host, $hosts, true);
    }

    /**
     * @param  list<string>  $extraHosts
     * @return array{path:string, content_type:?string}
     */
    private function download(string $url, int $maxBytes, array $extraHosts): array
    {
        $current = $url;
        $hosts = array_merge(config('security.remote_file_hosts', []), $extraHosts);

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            if (! $this->isAllowedFor($current, $hosts)) {
                throw new \InvalidArgumentException('Remote file origin is not allowed.');
            }

            $temporaryPath = tempnam(sys_get_temp_dir(), 'charbook-remote-');
            if ($temporaryPath === false) {
                throw new RuntimeException('Unable to create a temporary file.');
            }

            try {
                $response = Http::connectTimeout(8)
                    ->timeout(60)
                    ->withUserAgent('CharBookLibrary/1.0')
                    ->withOptions([
                        'allow_redirects' => false,
                        'sink' => $temporaryPath,
                        'progress' => static function (
                            float $downloadTotal,
                            float $downloadedBytes,
                            float $uploadTotal,
                            float $uploadedBytes,
                        ) use ($maxBytes): void {
                            if ($downloadTotal > $maxBytes || $downloadedBytes > $maxBytes) {
                                throw new RuntimeException('Remote file exceeds the configured size limit.');
                            }
                        },
                    ])
                    ->get($current);
            } catch (\Throwable $exception) {
                @unlink($temporaryPath);
                throw new RuntimeException('Remote file request failed.', previous: $exception);
            }

            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $location = $response->header('Location');
                @unlink($temporaryPath);

                if (! is_string($location) || $location === '' || $redirects === self::MAX_REDIRECTS) {
                    throw new RuntimeException('Remote file redirect is invalid.');
                }

                $current = (string) UriResolver::resolve(new Uri($current), new Uri($location));

                continue;
            }

            if (! $response->successful()) {
                @unlink($temporaryPath);
                throw new RuntimeException('Remote file origin returned an error.');
            }

            if ((filesize($temporaryPath) ?: 0) > $maxBytes) {
                @unlink($temporaryPath);
                throw new RuntimeException('Remote file exceeds the configured size limit.');
            }

            return [
                'path' => $temporaryPath,
                'content_type' => $response->header('Content-Type'),
            ];
        }

        throw new RuntimeException('Remote file request failed.');
    }

    /** @return array{path:string, content_type:?string}|null */
    private function downloadFromMirror(string $url, int $maxBytes): ?array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $mirrorHost = config('security.remote_file_mirrors', [])[$host] ?? null;

        if (! is_string($mirrorHost) || $mirrorHost === '' || $mirrorHost === $host) {
            return null;
        }

        $mirrorUrl = (string) (new Uri($url))->withHost($mirrorHost);

        try {
            $remote = $this->download($mirrorUrl, $maxBytes, [$mirrorHost]);
        } catch (RuntimeException|\InvalidArgumentException) {
            return null;
        }

        Log::warning('Remote file served from the official mirror.', ['host' => $host, 'mirror' => $mirrorHost]);

        return $remote;
    }

    /** @param array{path:string, content_type:?string} $remote */
    private function keepCopy(string $url, array $remote): void
    {
        $type = strtolower((string) $remote['content_type']);
        if (str_starts_with($type, 'text/html')) {
            return;
        }

        try {
            $disk = Storage::disk('local');
            $key = $this->copyKey($url);
            $size = filesize($remote['path']) ?: 0;

            if ($size === 0 || ($disk->exists($key) && $disk->size($key) === $size)) {
                return;
            }

            $stream = fopen($remote['path'], 'rb');
            if ($stream === false) {
                return;
            }

            try {
                $written = $disk->put($key.'.part', $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (! $written || $disk->size($key.'.part') !== $size || ! $disk->move($key.'.part', $key)) {
                $disk->delete($key.'.part');
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /** @return array{path:string, content_type:?string}|null */
    private function storedCopy(string $url, int $maxBytes): ?array
    {
        try {
            $disk = Storage::disk('local');
            $key = $this->copyKey($url);

            if (! $disk->exists($key) || $disk->size($key) > $maxBytes) {
                return null;
            }

            $temporaryPath = tempnam(sys_get_temp_dir(), 'charbook-remote-');
            if ($temporaryPath === false) {
                return null;
            }

            $stream = $disk->readStream($key);
            try {
                if (! is_resource($stream) || file_put_contents($temporaryPath, $stream) === false) {
                    @unlink($temporaryPath);

                    return null;
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        Log::warning('Remote file origin unavailable; served the stored copy.', [
            'host' => strtolower((string) parse_url($url, PHP_URL_HOST)),
        ]);

        return ['path' => $temporaryPath, 'content_type' => null];
    }

    private function copyKey(string $url): string
    {
        return self::COPY_DIR.'/'.sha1($url);
    }
}
