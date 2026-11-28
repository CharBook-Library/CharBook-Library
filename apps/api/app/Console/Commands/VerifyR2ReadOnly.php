<?php

namespace App\Console\Commands;

use App\Services\MediaStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

class VerifyR2ReadOnly extends Command
{
    protected $signature = 'r2:verify-read {--book-path= : Key of an existing private object in charbook-books} {--cover-path= : Key of an existing public object in charbook-covers}';

    protected $description = 'Comprueba la lectura de objetos existentes en R2 sin escribir ni eliminar archivos.';

    public function handle(MediaStorage $mediaStorage): int
    {
        if (! app()->environment('production')) {
            $this->error('Esta comprobación debe ejecutarse desde el entorno production de Laravel Cloud.');

            return self::FAILURE;
        }

        $bookPath = (string) $this->option('book-path');
        $coverPath = (string) $this->option('cover-path');
        if (! $this->isSafeObjectKey($bookPath) || ! $this->isSafeObjectKey($coverPath, 'covers')) {
            $this->error('Indica las claves existentes de un objeto privado y una portada pública.');

            return self::FAILURE;
        }

        $books = config('filesystems.disks.r2_books', []);
        $covers = config('filesystems.disks.r2_covers', []);
        $booksBucket = is_array($books) ? (string) ($books['bucket'] ?? '') : '';
        $coversBucket = is_array($covers) ? (string) ($covers['bucket'] ?? '') : '';

        if ($booksBucket === '' || $coversBucket === '' || hash_equals($booksBucket, $coversBucket)) {
            $this->error('Los buckets privados y públicos deben estar configurados por separado.');

            return self::FAILURE;
        }
        if (! empty($books['url'])) {
            $this->error('El disco privado r2_books no debe tener una URL pública configurada.');

            return self::FAILURE;
        }

        try {
            if ($mediaStorage->privateDiskFor($bookPath) !== 'r2_books') {
                $this->error('El objeto privado no está disponible en el bucket r2_books.');

                return self::FAILURE;
            }

            $privateDisk = Storage::disk('r2_books');
            $stream = $privateDisk->readStream($bookPath);
            if (! is_resource($stream)) {
                throw new \RuntimeException('No se pudo abrir el objeto privado.');
            }

            try {
                $firstByte = fread($stream, 1);
            } finally {
                fclose($stream);
            }

            if ($firstByte === false || $firstByte === '') {
                throw new \RuntimeException('La lectura del objeto privado no devolvió bytes.');
            }

            $this->info('charbook-books: HeadObject y lectura autorizada del primer byte correctos.');
        } catch (Throwable $e) {
            $this->error('Falló la lectura privada de R2 ('.$e::class.'). No se muestran detalles del proveedor.');

            return self::FAILURE;
        }

        try {
            $coverDiskName = $mediaStorage->coverDiskFor($coverPath);
        } catch (Throwable $e) {
            $this->error('charbook-covers: falló el HeadObject autenticado ('.$e::class.'). Revisa el secreto y sus permisos.');

            return self::FAILURE;
        }

        if ($coverDiskName !== 'r2_covers') {
            $this->error('charbook-covers: no se confirmó el objeto; revisa la configuración y que la clave exista.');

            return self::FAILURE;
        }

        $this->info('charbook-covers: HeadObject autenticado correcto.');

        try {

            $publicUrl = Storage::disk('r2_covers')->url($coverPath);
            $configuredUrl = (string) ($covers['url'] ?? '');
            $expectedHost = parse_url($configuredUrl, PHP_URL_HOST);
            $actual = is_string($publicUrl) ? parse_url($publicUrl) : false;

            if (! is_array($actual)) {
                $this->error('charbook-covers: no se pudo construir una URL pública para el objeto.');

                return self::FAILURE;
            }
            if (($actual['scheme'] ?? null) !== 'https'
                || ! is_string($expectedHost)
                || strtolower($expectedHost) !== 'media.charbooklibrary.com'
                || strtolower((string) ($actual['host'] ?? '')) !== strtolower($expectedHost)) {
                $this->error('charbook-covers: la URL no usa HTTPS en media.charbooklibrary.com.');

                return self::FAILURE;
            }
            if (isset($actual['user']) || isset($actual['pass']) || isset($actual['query']) || isset($actual['fragment'])) {
                $this->error('La URL pública contiene componentes que no están permitidos.');

                return self::FAILURE;
            }

            $response = Http::timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->head($publicUrl);

            if ($response->status() !== 200) {
                $this->error('media.charbooklibrary.com: HEAD respondió HTTP '.$response->status().'.');

                return self::FAILURE;
            }

            $this->info('media.charbooklibrary.com: HEAD HTTPS correcto (HTTP 200).');
        } catch (Throwable $e) {
            $this->error('Falló la solicitud HEAD HTTPS de la portada ('.$e::class.'). No se muestran detalles del proveedor.');

            return self::FAILURE;
        }

        $this->info('Verificación terminada. No se escribió ni eliminó ningún objeto.');

        return self::SUCCESS;
    }

    private function isSafeObjectKey(string $key, ?string $requiredPrefix = null): bool
    {
        if ($key === ''
            || trim($key) !== $key
            || str_starts_with($key, '/')
            || str_contains($key, '\\')
            || preg_match('/[\x00-\x1F\x7F?#]/', $key) === 1) {
            return false;
        }

        if ($requiredPrefix !== null && ! str_starts_with($key, $requiredPrefix.'/')) {
            return false;
        }

        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
