<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserCardResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReaderSearchController extends Controller
{
    /**
     * GET /api/users/search?q=
     * Busca lectores por nombre o username (perfiles públicos).
     */
    public function __invoke(Request $request): JsonResponse
    {
        // Guarda de tipo antes de castear: `?q[]=x` llega como array y
        // `(string) $array` es un «Array to string conversion» que Laravel
        // convierte en ErrorException → 500 público. Un tipo inesperado se trata
        // como término ausente.
        $raw = $request->query('q');
        $term = (is_string($raw) || is_int($raw) || is_float($raw)) ? trim((string) $raw) : '';

        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []]);
        }

        $like = '%' . $term . '%';

        $users = User::query()
            ->where('is_public_profile', true)
            ->where(function ($q) use ($like) {
                $q->where('name', 'ILIKE', $like)
                    ->orWhere('username', 'ILIKE', $like);
            })
            ->withCount('followers')
            ->withCreatorLevelData() // evita el N+1 de creator_level al serializar
            ->orderByDesc('followers_count')
            ->limit(20)
            ->get();

        // Una sola consulta de seguimiento para todo el listado (sin N+1).
        User::markFollowedBy($users, $request->user('sanctum'));

        return UserCardResource::collection($users)->response();
    }
}
