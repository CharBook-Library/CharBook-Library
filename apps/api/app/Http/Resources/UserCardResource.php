<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Versión ligera de un usuario para listados (seguidores, seguidos,
 * autores de reviews). No expone email ni datos sensibles.
 */
class UserCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Guard 'sanctum' explícito: estas rutas son públicas (no van detrás de
        // auth:sanctum) pero el front envía Bearer, así resolvemos al espectador.
        $viewer = $request->user('sanctum');

        // is_following se resuelve desde la marca precalculada por el controlador
        // (User::markFollowedBy) con UNA sola consulta para todo el listado — evita
        // el EXISTS por fila (N+1). `viewerIsFollowing` es una propiedad transitoria
        // no persistible. El fallback por isFollowing() solo actúa si el controlador
        // no marcó (no ocurre en los listados actuales) y conserva el valor exacto
        // (nunca devuelve false silencioso para un usuario autenticado).
        $marked = $this->resource->viewerIsFollowing;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'avatar' => $this->avatar,
            'bio' => $this->bio,
            'is_following' => is_bool($marked)
                ? $marked
                : ($viewer !== null && $viewer->isFollowing($this->resource)),
            'is_me' => $viewer?->id === $this->id,
            // Tier visual (none | basic | verified | featured)
            'creator_level' => $this->creator_level,
        ];
    }
}
