<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Persistent storage for creator uploads. Local public storage is a development
 * fallback only; production writes require the dedicated R2 buckets.
 */
class MediaStorage
{
    public function privateWriteDisk(): string
    {
        return $this->writeDisk('r2_books', false);
    }

    public function coverWriteDisk(): string
    {
        return $this->writeDisk('r2_covers', true);
    }

    public function temporaryPrivateWriteDisk(): string
    {
        if (! app()->environment('production')) {
            return 'local';
        }

        if (! $this->isConfigured('r2_books', false)) {
            abort(503, 'Cloudflare R2 privado no está configurado.');
        }

        return 'r2_books';
    }

    public function storeUploaded(UploadedFile $file, string $path, bool $cover = false): string
    {
        $disk = $cover ? $this->coverWriteDisk() : $this->privateWriteDisk();
        $stored = $file->storeAs('', $path, $disk);
        if (! is_string($stored) || $stored === '') {
            throw new RuntimeException('No se pudo guardar el archivo en el almacenamiento persistente.');
        }

        return $disk;
    }

    public function put(string $path, string $contents, bool $cover = false): string
    {
        $disk = $cover ? $this->coverWriteDisk() : $this->privateWriteDisk();
        if (! Storage::disk($disk)->put($path, $contents)) {
            throw new RuntimeException('No se pudo guardar el archivo en el almacenamiento persistente.');
        }

        return $disk;
    }

    public function storeTemporaryUploaded(UploadedFile $file, string $path): void
    {
        $disk = $this->temporaryPrivateWriteDisk();
        $stored = $file->storeAs('', $path, $disk);
        if (! is_string($stored) || $stored === '') {
            throw new RuntimeException('No se pudo guardar el archivo temporal privado.');
        }
    }

    public function putTemporary(string $path, string $contents): void
    {
        $disk = $this->temporaryPrivateWriteDisk();
        if (! Storage::disk($disk)->put($path, $contents)) {
            throw new RuntimeException('No se pudo guardar el archivo temporal privado.');
        }
    }

    /** @return array{path:string, temporary:bool}|null */
    public function temporaryLocalPath(string $path, int $maxBytes): ?array
    {
        $disk = $this->temporaryPrivateDiskFor($path);
        if (! $disk) {
            return null;
        }
        if ($disk === 'local') {
            return ['path' => Storage::disk('local')->path($path), 'temporary' => false];
        }

        $storage = Storage::disk($disk);
        if ($storage->size($path) > $maxBytes) {
            throw new RuntimeException('El archivo temporal supera el tamaño registrado.');
        }

        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('No se pudo leer el archivo temporal privado.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'charbook-private-');
        if (! is_string($temporaryPath)) {
            fclose($stream);
            throw new RuntimeException('No se pudo preparar el archivo temporal de lectura.');
        }

        $output = fopen($temporaryPath, 'wb');
        if (! is_resource($output)) {
            fclose($stream);
            @unlink($temporaryPath);
            throw new RuntimeException('No se pudo preparar el archivo temporal de lectura.');
        }

        $copied = stream_copy_to_stream($stream, $output, $maxBytes + 1);
        fclose($stream);
        fclose($output);
        if (! is_int($copied) || $copied > $maxBytes) {
            @unlink($temporaryPath);
            throw new RuntimeException('El archivo temporal supera el tamaño permitido.');
        }

        return ['path' => $temporaryPath, 'temporary' => true];
    }

    public function temporaryContents(string $path): ?string
    {
        $disk = $this->temporaryPrivateDiskFor($path);
        if (! $disk) {
            return null;
        }

        return Storage::disk($disk)->get($path);
    }

    public function deleteTemporary(string $path): void
    {
        foreach (['r2_books', 'local'] as $disk) {
            try {
                if ($disk === 'r2_books' && (! app()->environment('production')
                    || ! $this->isConfigured('r2_books', false))) {
                    continue;
                }
                Storage::disk($disk)->delete($path);
            } catch (\Throwable $e) {
                Log::warning('No se pudo borrar un archivo temporal privado.', [
                    'disk' => $disk,
                    'exception' => $e::class,
                ]);
            }
        }
    }

    /** The R2 bucket is checked first; public is only a legacy/development fallback. */
    public function privateDiskFor(string $path): ?string
    {
        if (app()->environment('production')) {
            if (! $this->isConfigured('r2_books', false)) {
                return null;
            }

            try {
                return Storage::disk('r2_books')->exists($path) ? 'r2_books' : null;
            } catch (\Throwable) {
                // Fail closed if production storage is unavailable.
                return null;
            }
        }

        try {
            return Storage::disk('public')->exists($path) ? 'public' : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function coverUrl(string $path): ?string
    {
        try {
            if ($this->coverDiskFor($path) === 'r2_covers') {
                return Storage::disk('r2_covers')->url($path);
            }
        } catch (\Throwable) {
            // Fall through to a legacy local cover if it still exists.
        }

        try {
            return Storage::disk('public')->exists($path)
                ? Storage::disk('public')->url($path)
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Checks only the configured R2 covers bucket, without falling back to local storage. */
    public function coverDiskFor(string $path): ?string
    {
        if (! app()->environment('production') || ! $this->isConfigured('r2_covers', true)) {
            return null;
        }

        return Storage::disk('r2_covers')->exists($path) ? 'r2_covers' : null;
    }

    private function temporaryPrivateDiskFor(string $path): ?string
    {
        if (app()->environment('production') && $this->isConfigured('r2_books', false)) {
            try {
                if (Storage::disk('r2_books')->exists($path)) {
                    return 'r2_books';
                }
            } catch (\Throwable) {
                // Fall through to legacy local import data.
            }
        }

        try {
            return Storage::disk('local')->exists($path) ? 'local' : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function deletePrivate(string $path): void
    {
        $this->deleteFromDisks($path, ['r2_books', 'public']);
    }

    public function deleteCover(string $path): void
    {
        $this->deleteFromDisks($path, ['r2_covers', 'public']);
    }

    private function writeDisk(string $disk, bool $cover): string
    {
        if (! app()->environment('production')) {
            return 'public';
        }

        if (! $this->isConfigured($disk, $cover)) {
            abort(503, $cover
                ? 'Cloudflare R2 de portadas no está configurado.'
                : 'Cloudflare R2 privado no está configurado.');
        }

        return $disk;
    }

    private function isConfigured(string $disk, bool $cover): bool
    {
        $config = config("filesystems.disks.{$disk}", []);
        $configured = is_array($config)
            && ! empty($config['key'])
            && ! empty($config['secret'])
            && ! empty($config['bucket'])
            && ! empty($config['endpoint']);

        if (! $configured) {
            return false;
        }

        $endpoint = parse_url((string) $config['endpoint']);
        if (! is_array($endpoint)) {
            return false;
        }
        $endpointHost = strtolower((string) ($endpoint['host'] ?? ''));
        if (($endpoint['scheme'] ?? null) !== 'https'
            || ! str_ends_with($endpointHost, '.r2.cloudflarestorage.com')
            || isset($endpoint['user'])
            || isset($endpoint['pass'])) {
            return false;
        }

        if (! $cover) {
            return true;
        }

        $publicUrl = parse_url((string) ($config['url'] ?? ''));
        if (! is_array($publicUrl)) {
            return false;
        }
        $publicHost = strtolower((string) ($publicUrl['host'] ?? ''));

        return ($publicUrl['scheme'] ?? null) === 'https'
            && $publicHost !== ''
            && $publicHost !== 'r2.dev'
            && ! str_ends_with($publicHost, '.r2.dev');
    }

    /** @param list<string> $disks */
    private function deleteFromDisks(string $path, array $disks): void
    {
        foreach ($disks as $disk) {
            try {
                if ($disk !== 'public' && (! app()->environment('production')
                    || ! $this->isConfigured($disk, $disk === 'r2_covers'))) {
                    continue;
                }
                Storage::disk($disk)->delete($path);
            } catch (\Throwable $e) {
                Log::warning('No se pudo borrar un archivo antiguo del almacenamiento.', [
                    'disk' => $disk,
                    'exception' => $e::class,
                ]);
            }
        }
    }
}
