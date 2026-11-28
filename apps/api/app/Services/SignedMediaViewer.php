<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/** Resolves and revalidates the identity bound into short-lived media URLs. */
class SignedMediaViewer
{
    public function resolve(Request $request): ?User
    {
        $id = filter_var($request->query('viewer'), FILTER_VALIDATE_INT);
        abort_unless($id !== false && $id !== null && $id >= 0, 403, 'Firma de contenido inválida.');

        $authenticated = $request->user('sanctum');
        abort_if($authenticated && (int) $authenticated->id !== (int) $id, 403, 'La URL pertenece a otra cuenta.');

        $viewer = $id > 0 ? User::query()->findOrFail($id) : null;
        if ($viewer && ($blocked = app(AccountStatusService::class)->blockedResponse($viewer))) {
            throw new HttpResponseException($blocked);
        }

        return $viewer;
    }
}
