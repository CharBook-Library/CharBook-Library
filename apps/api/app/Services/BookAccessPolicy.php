<?php

namespace App\Services;

use App\Models\Book;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * SERVICIO DE DOMINIO (NO es una Policy de Laravel: vive en App\Services, no en
 * App\Policies, no se registra en AuthServiceProvider ni se invoca vía Gate/
 * authorize()/can()). Los controladores lo inyectan y llaman a sus métodos
 * directamente. El nombre "Policy" describe su rol de política de acceso de dominio.
 *
 * Puerta ÚNICA de acceso a obras y a sus archivos (SecureFileController,
 * BookController::fileProxy, MonetizationController::bookAccess). Distingue:
 *   1. VISIBILIDAD pública: Book::isPubliclyVisible().
 *   2. BYPASS por identidad: propietario o staff.
 *   3. ENTITLEMENT económico del archivo COMPLETO: delegado en UnlockService, la
 *      fuente canónica de la economía por capítulo (protectedChapters /
 *      isBookFileTrulyPublic / canAccessFullBookFile). NO se duplica aquí la
 *      fórmula de coin_price / free_chapters / early_access / unlocks / Premium Plus.
 */
class BookAccessPolicy
{
    /** Roles de staff con acceso a obras no públicas y sin entitlement. */
    private const STAFF_ROLES = ['admin', 'super_admin', 'moderator'];

    public function __construct(private readonly UnlockService $unlocks) {}

    // ─────────────── Visibilidad ───────────────

    /** Propietario o staff: bypass de visibilidad y de entitlement. */
    public function canBypassVisibility(?User $user, Book $book): bool
    {
        if (! $user) {
            return false;
        }

        if ($book->creator_id !== null && (int) $book->creator_id === (int) $user->id) {
            return true;
        }

        return $user->hasAnyRole(self::STAFF_ROLES);
    }

    /** ¿Puede VER la obra (metadatos, capítulos, paywall)? Pública o bypass. */
    public function canView(?User $user, Book $book): bool
    {
        return $book->isPubliclyVisible() || $this->canBypassVisibility($user, $book);
    }

    /** Aborta 404 (no divulgación) si no puede ver la obra. */
    public function assertViewable(?User $user, Book $book): void
    {
        abort_unless($this->canView($user, $book), 404);
    }

    // ─────────────── Acceso al archivo (economía canónica delegada) ───────────────

    /**
     * Archivo REALMENTE público: visible + sin ninguna barrera económica actual
     * (delegado en UnlockService). Solo estos se sirven por la ruta pública firmada.
     */
    public function isTrulyPublicFile(Book $book): bool
    {
        return $book->isPubliclyVisible() && $this->unlocks->isBookFileTrulyPublic($book);
    }

    /** DERECHO económico al archivo completo (canónico, vía UnlockService). */
    public function hasFileEntitlement(?User $user, Book $book): bool
    {
        return $this->unlocks->canAccessFullBookFile($user, $book);
    }

    /**
     * Puerta COMPLETA de acceso al archivo: visibilidad + (propietario/staff O
     * entitlement económico vigente). 404 si no es visible (no divulgación); 403 si
     * es visible pero sin derecho.
     */
    public function assertFileAccess(?User $user, Book $book): void
    {
        $this->assertViewable($user, $book);

        if ($this->canBypassVisibility($user, $book)) {
            return;
        }

        abort_unless($this->hasFileEntitlement($user, $book), 403, 'No tienes acceso a este archivo.');
    }

    // ─────────────── Resolución CANÓNICA del archivo ───────────────

    /** Discos locales de desarrollo; producción usa únicamente R2 privado. */
    private const FILE_DISKS = ['r2_books', 'public'];

    /**
     * Resolución ÚNICA del objeto de un libro: {disk, path, exists, fingerprint}.
     * La usan por igual SecureFileController (emisión) y BookController::fileProxy
     * (entrega y verificación), de modo que la firma y la entrega hablan del MISMO
     * archivo. El fingerprint deriva de la IDENTIDAD REAL del objeto (checksum de
     * contenido del almacenamiento) + el disco, no de metadatos de la BD.
     *
     * @return array{disk: ?string, path: string, exists: bool, fingerprint: string}
     */
    public function resolveBookFile(Book $book): array
    {
        $path = (string) $book->file_path;
        if ($path === '') {
            return ['disk' => null, 'path' => $path, 'exists' => false, 'fingerprint' => ''];
        }

        $disks = app()->environment('production') ? ['r2_books'] : self::FILE_DISKS;

        foreach ($disks as $disk) {
            try {
                if (Storage::disk($disk)->exists($path)) {
                    return [
                        'disk' => $disk,
                        'path' => $path,
                        'exists' => true,
                        'fingerprint' => $this->computeFingerprint($disk, $path),
                    ];
                }
            } catch (\Throwable) {
                // Disco no disponible (p. ej. R2 sin credenciales en dev) → siguiente.
            }
        }

        return ['disk' => null, 'path' => $path, 'exists' => false, 'fingerprint' => ''];
    }

    /**
     * Fingerprint OPACO ligado a la IDENTIDAD REAL del objeto (no a la ruta ni a la
     * BD): disco canónico + checksum del contenido del almacenamiento. Si el adaptador
     * no expone checksum, fallback FAIL-CLOSED a tamaño + lastModified REALES del
     * almacenamiento (detecta sustitución de contenido). Si ni eso es resoluble, el
     * fingerprint es irreproducible → la URL queda inservible (denegación).
     */
    private function computeFingerprint(string $disk, string $path): string
    {
        try {
            $identity = Storage::disk($disk)->checksum($path);
        } catch (\Throwable) {
            $identity = null;
        }

        if (! is_string($identity) || $identity === '') {
            try {
                $identity = 'sz:'.Storage::disk($disk)->size($path).'|mt:'.Storage::disk($disk)->lastModified($path);
            } catch (\Throwable) {
                return hash('sha256', 'unresolved:'.$disk.'|'.$path.'|'.bin2hex(random_bytes(16)));
            }
        }

        return hash('sha256', $disk.'|'.$path.'|'.$identity);
    }

    /** Fingerprint del archivo canónico (delegado en resolveBookFile). */
    public function fileFingerprint(Book $book): string
    {
        return $this->resolveBookFile($book)['fingerprint'];
    }

    /** ¿Existe realmente el objeto en su disco canónico? */
    public function fileExists(Book $book): bool
    {
        return $this->resolveBookFile($book)['exists'];
    }
}
