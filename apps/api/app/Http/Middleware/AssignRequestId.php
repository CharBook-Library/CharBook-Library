<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Correlación de logs por petición.
 *
 * Genera SIEMPRE un request_id propio (UUID); no se confía en cabeceras
 * entrantes para evitar inyectar identificadores falsos en los logs. El id:
 *  - viaja en TODO log de la petición vía Log::withContext();
 *  - se devuelve al cliente en la cabecera X-Request-Id (para que soporte
 *    pueda pedir "pásame el id del error" y localizar el rastro exacto).
 *
 * Best-effort: si el contexto de log falla, la petición sigue su curso.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = (string) Str::uuid();

        try {
            Log::withContext([
                'request_id' => $requestId,
                'method' => $request->method(),
                'path' => mb_substr($request->path(), 0, 120),
            ]);
        } catch (\Throwable) {
            // El logging nunca debe romper la petición.
        }

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }
}
