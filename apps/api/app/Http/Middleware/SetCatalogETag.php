<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Valida respuestas de catálogo con ETag + If-None-Match → 304.
 *
 * Decisión deliberada: se eligió CACHÉ DE VALIDACIÓN en vez de un almacén de
 * respuestas (`Cache::remember` sobre el JSON). Un almacén obliga a invalidar a
 * mano en cada publicación, ocultación, cuarentena, edición de categorías o
 * reindexación, y el propio roadmap avisa de que «una mala invalidación puede
 * servir datos viejos». Aquí el ETag se deriva del CONTENIDO, así que la
 * invalidación es automática: si la respuesta cambia, el hash cambia. No existe
 * ventana en la que se pueda servir algo obsoleto.
 *
 * Lo que ahorra: el cuerpo de la respuesta en la red y el trabajo de parseo y
 * render del cliente. La consulta a la base sí se ejecuta —es el precio de no
 * arriesgar datos viejos—.
 *
 * `private` porque una misma URL puede responder distinto según el espectador
 * (por ejemplo `liked_by_me`): ninguna caché compartida debe reutilizarla.
 */
class SetCatalogETag
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Solo lecturas correctas. Un 404 o un 500 no se validan: el cliente debe
        // volver a preguntar siempre.
        if (! $request->isMethodCacheable() || $response->getStatusCode() !== 200) {
            return $response;
        }

        // Las respuestas en streaming no tienen cuerpo que hashear.
        if (! $response->headers->has('Content-Type')
            || $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            || $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return $response;
        }

        $body = $response->getContent();
        if ($body === false || $body === '') {
            return $response;
        }

        // xxh128 es rápido y no criptográfico a propósito: un ETag es un
        // identificador de versión, no una firma de seguridad.
        $etag = '"'.hash('xxh128', $body).'"';
        $response->headers->set('ETag', $etag);

        // `no-cache` NO significa «no cachear»: significa «guarda, pero revalida
        // siempre antes de usar». Es justo lo que hace seguro este esquema.
        $response->headers->set('Cache-Control', 'private, no-cache');

        if ($this->clientAlreadyHas($request, $etag)) {
            // 304: Symfony vacía el cuerpo y conserva el ETag.
            $response->setNotModified();
        }

        return $response;
    }

    /**
     * If-None-Match admite una lista y el comodín `*`. La comparación es débil:
     * `W/"abc"` y `"abc"` identifican la misma versión.
     */
    private function clientAlreadyHas(Request $request, string $etag): bool
    {
        $header = $request->headers->get('If-None-Match');

        if ($header === null || $header === '') {
            return false;
        }

        if (trim($header) === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }

            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
