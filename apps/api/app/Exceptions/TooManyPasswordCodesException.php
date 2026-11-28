<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Se alcanzó el límite de envíos de código para crear la primera contraseña.
 *
 * Conserva el status 422 y el mensaje humano de siempre (compatibilidad con el
 * cliente actual, que lee `errors.email`), pero añade `retry_after_seconds`
 * MACHINE-READABLE para que la interfaz no tenga que sacar los segundos
 * parseando texto. Solo viaja ese entero: nunca la clave del limitador, el
 * correo, el código ni ningún hash.
 */
class TooManyPasswordCodesException extends \RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Demasiados códigos enviados.');
    }

    public function render(Request $request): JsonResponse
    {
        $message = "Demasiados códigos enviados. Intenta de nuevo en {$this->retryAfterSeconds} segundos.";

        return response()->json([
            'message' => $message,
            // Se mantiene la forma de error de validación para no romper a
            // quienes ya leen `errors.email`.
            'errors' => ['email' => [$message]],
            'retry_after_seconds' => $this->retryAfterSeconds,
        ], 422);
    }
}
