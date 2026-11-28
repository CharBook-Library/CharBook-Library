<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Services\BookAccessPolicy;
use App\Services\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Contenido protegido (EPUB/PDF/audio/imágenes): SOLO se sirve mediante URLs
 * firmadas temporales tras validar el derecho con BookAccessPolicy (fuente única).
 * La entrega la realiza siempre la app (BookController::fileProxy), que re-verifica
 * en cada uso; nunca se devuelve una URL directa de R2 (no sería revocable).
 */
class SecureFileController extends Controller
{
    public function __construct(
        private readonly BookAccessPolicy $access,
        private readonly UnlockService $unlocks,
    ) {}

    /** GET /books/{slug}/secure-file — URL firmada (15 min) si el usuario tiene derecho. */
    public function bookFile(Request $request, Book $book): JsonResponse
    {
        $user = $request->user();

        // Puerta COMPLETA (fuente única): visibilidad + (propietario/staff O
        // entitlement económico vigente). 404 si no es visible (no divulgación);
        // 403 si es visible pero sin derecho de compra. Un comprador de una obra
        // ocultada por moderación queda revocado (salvo propietario/staff).
        $this->access->assertFileAccess($user, $book);

        // Resolución CANÓNICA única (disco + existencia + fingerprint). El objeto debe
        // EXISTIR realmente (no basta file_path). No se expone disk ni ruta: 404.
        $resolved = $this->access->resolveBookFile($book);
        abort_unless($resolved['exists'], 404, 'Esta obra no tiene archivo.');

        // La entrega SIEMPRE pasa por la app (fileProxy transmite desde el disco
        // canónico y re-verifica en cada uso). NUNCA se devuelve una presignada directa
        // de R2. 'v' = fingerprint del objeto real (firmado): si el archivo se
        // sustituye o cambia de disco, la URL anterior deja de servir.
        //   - Archivo REALMENTE público (gratuito, sin capítulos protegidos/no
        //     publicados) → ruta firmada pública, utilizable sin sesión.
        //   - Cualquier otro (compra/unlock/Premium Plus/catálogo/propietario/staff)
        //     → ruta firmada + autenticada y LIGADA al destinatario (parámetro 'u'
        //     firmado): fileProxy exige que el solicitante sea ese destinatario y
        //     re-chequea el entitlement en vivo. La URL no es compartible.
        $params = [
            'book' => $book->slug,
            'v' => $resolved['fingerprint'],
        ];

        if ($this->access->isTrulyPublicFile($book)) {
            $url = URL::temporarySignedRoute('books.file-proxy.signed', now()->addMinutes(15), $params);
        } else {
            $params['u'] = $user->id;
            $url = URL::temporarySignedRoute('books.file-proxy.private', now()->addMinutes(15), $params);

            if ($book->isPaidWork()) {
                $work = $this->unlocks->workAccess($user, $book);
                if ($work['reason'] === 'subscription') {
                    $this->unlocks->recordSubscriptionRead($user, $book, null, (int) $work['price']);
                }
            }
        }

        return response()->json(['url' => $url, 'expires_in' => 900]);
    }
}
