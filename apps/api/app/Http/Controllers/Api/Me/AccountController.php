<?php

namespace App\Http\Controllers\Api\Me;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Account\PasswordSetupChallenge;
use App\Services\FileGuard;
use App\Services\MediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Endpoints de cuenta: subir avatar, cambiar contraseña, preferencias, suscripción…
 */
class AccountController extends Controller
{
    /** POST /api/me/avatar (multipart) */
    public function uploadAvatar(Request $request, MediaStorage $mediaStorage): JsonResponse
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);

        // Validación de seguridad real (MIME + getimagesize). Alineado a JPG/PNG/WebP.
        $ext = app(FileGuard::class)->validateImage($request->file('avatar'), 'avatar');

        $user = $request->user();
        $path = 'avatars/' . $user->id . '/' . Str::random(40) . '.' . $ext;
        $mediaStorage->storeUploaded($request->file('avatar'), $path, cover: true);
        $url = $mediaStorage->coverUrl($path);
        abort_unless($url, 503, 'No se pudo publicar el avatar en el almacenamiento de medios.');

        try {
            $user->update(['avatar' => $url]);
        } catch (\Throwable $e) {
            $mediaStorage->deleteCover($path);
            throw $e;
        }

        return response()->json([
            'avatar' => $url,
            'message' => 'Foto de perfil actualizada.',
        ]);
    }

    /** PATCH /api/me/account — actualiza name/username/bio */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'username' => [
                'sometimes', 'string', 'max:30',
                'regex:/^[a-z0-9_]+$/i',
                'unique:users,username,' . $request->user()->id,
            ],
            'bio' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_public_profile' => ['sometimes', 'boolean'],
        ]);
        $request->user()->update($data);
        return response()->json([
            'data' => $request->user()->fresh(),
            'message' => 'Perfil actualizado.',
        ]);
    }

    /**
     * POST /api/me/password/challenge
     * Envía el código de verificación necesario para CREAR una contraseña en una
     * cuenta que hoy entra solo con Google. Sin este paso, un bearer token
     * robado podría fabricar una credencial permanente.
     */
    public function sendPasswordChallenge(Request $request, PasswordSetupChallenge $challenge): JsonResponse
    {
        $user = $request->user();

        if ($user->password) {
            throw ValidationException::withMessages([
                'password' => ['Tu cuenta ya tiene contraseña: usa tu contraseña actual para cambiarla.'],
            ]);
        }

        // Solo se propagan los dos relojes; nunca el código, el hash, la clave
        // del limitador ni el correo.
        ['expires_in_minutes' => $expiresIn, 'retry_after_seconds' => $retryAfter] = $challenge->send($user);

        return response()->json([
            'message' => 'Código enviado a tu correo.',
            'expires_in_minutes' => $expiresIn,
            'retry_after_seconds' => $retryAfter,
        ]);
    }

    /** PATCH /api/me/password */
    public function changePassword(Request $request, PasswordSetupChallenge $challenge): JsonResponse
    {
        $user = $request->user();
        $hasLocalPassword = (bool) $user->password;

        $rules = [
            'password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
        ];

        if ($hasLocalPassword) {
            // Flujo normal: quien ya tiene contraseña demuestra que la conoce.
            $rules['current_password'] = ['required', 'current_password'];
        } else {
            // Cuenta SIN credencial local (Google): la sesión actual no prueba
            // identidad suficiente para crear una credencial permanente. Se exige
            // un código enviado al correo confirmado — verificación FUERA de la
            // sesión. Antes este caso se saltaba el guard por completo y bastaba
            // un bearer token para fijar contraseña (persistencia de takeover).
            $rules['email_code'] = ['required', 'string', 'size:6'];
        }

        $data = $request->validate($rules);

        if (! $hasLocalPassword && ! $challenge->verify($user, $data['email_code'])) {
            Log::channel('security')->warning(
                'Intento fallido de crear contraseña en cuenta sin credencial local.',
                ['user_id' => $user->id]
            );
            throw ValidationException::withMessages([
                'email_code' => ['Código incorrecto o expirado.'],
            ]);
        }

        $user->update(['password' => \Hash::make($data['password'])]);

        // Seguridad: un cambio de contraseña invalida las DEMÁS sesiones
        // (posible dispositivo robado/comprometido). Se conserva la sesión
        // actual para no expulsar a quien acaba de cambiarla. Coherente con
        // el flujo de recuperación, que revoca todos los tokens.
        $currentTokenId = $user->currentAccessToken()?->id;
        $revoked = $user->tokens()
            ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->delete();

        // Evento de seguridad SIN códigos ni secretos: solo qué pasó y a quién.
        Log::channel('security')->info(
            $hasLocalPassword
                ? 'Contraseña cambiada; otras sesiones revocadas.'
                : 'Contraseña creada en cuenta sin credencial local, tras verificación por correo; otras sesiones revocadas.',
            [
                'user_id' => $user->id,
                'revoked_sessions' => $revoked,
                'verification' => $hasLocalPassword ? 'current_password' : 'email_code',
            ]
        );

        return response()->json([
            'message' => 'Contraseña actualizada. Se cerraron tus otras sesiones.',
            'revoked_sessions' => $revoked,
        ]);
    }

    /** PATCH /api/me/preferences */
    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'theme' => ['sometimes', 'in:light,dark,system'],
            'reading_font' => ['sometimes', 'in:serif,sans,mono'],
            'reading_size' => ['sometimes', 'integer', 'min:80', 'max:160'],
            'email_frequency' => ['sometimes', 'in:realtime,daily,weekly,never'],
            'push_notifications' => ['sometimes', 'boolean'],
            'content_filter' => ['sometimes', 'in:safe,standard,explicit'],
            'autoplay_audio' => ['sometimes', 'boolean'],
            'locale' => ['sometimes', 'string', 'max:5'],
        ]);

        $user = $request->user();
        $prefs = array_merge($user->preferences ?? [], $data);
        $user->update(['preferences' => $prefs]);

        return response()->json(['data' => $prefs, 'message' => 'Preferencias guardadas.']);
    }

    /** GET /api/me/sessions — lista tokens activos */
    public function sessions(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();
        $sessions = $request->user()->tokens()->orderByDesc('created_at')->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'created_at' => $t->created_at?->toIso8601String(),
                'current' => $current && $t->id === $current->id,
            ]);
        return response()->json(['data' => $sessions]);
    }

    /** DELETE /api/me/sessions/{id} */
    public function revokeSession(Request $request, int $id): JsonResponse
    {
        $request->user()->tokens()->where('id', $id)->delete();
        return response()->json(['message' => 'Sesión cerrada.']);
    }

    /** GET /api/me/subscription */
    public function subscription(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'data' => [
                'tier' => $user->subscription_tier ?? 'free',
                'ends_at' => $user->subscription_ends_at?->toIso8601String(),
                'tiers_available' => [
                    ['key' => 'free', 'name' => 'Gratis', 'price' => 0, 'features' => ['Catálogo público', 'Reseñas', 'Comunidad']],
                    ['key' => 'plus', 'name' => 'Plus', 'price' => 4.99, 'features' => ['Sin publicidad', 'Modo lectura premium', 'Bookmarks ilimitados']],
                    ['key' => 'pro', 'name' => 'Pro', 'price' => 9.99, 'features' => ['Todo de Plus', 'Acceso anticipado', 'Apoya creadores con tips']],
                ],
            ],
        ]);
    }

    /** DELETE /api/me/account — elimina la cuenta tras reautenticar. */
    public function deleteAccount(Request $request): JsonResponse
    {
        $user = $request->user();
        $rules = [
            'confirm' => ['required', 'in:ELIMINAR'],
        ];
        if ($user->password) {
            $rules['password'] = ['required', 'current_password'];
        }
        $request->validate($rules);

        $deleted = DB::transaction(function () use ($user): bool {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($this->hasFinancialHistory($lockedUser)) {
                return false;
            }

            $lockedUser->tokens()->delete();
            $lockedUser->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json([
                'message' => 'Esta cuenta tiene historial financiero y requiere un proceso de cierre asistido.',
            ], 409);
        }

        return response()->json(['message' => 'Tu cuenta ha sido eliminada.']);
    }

    private function hasFinancialHistory(User $user): bool
    {
        if ($user->stripe_customer_id || $user->stripe_account_id) {
            return true;
        }

        $references = [
            ['coin_transactions', 'user_id'],
            ['subscriptions', 'user_id'],
            ['creator_coin_transactions', 'creator_id'],
            ['unlocks', 'user_id'],
            ['ad_rewards', 'user_id'],
            ['revenue_events', 'user_id'],
            ['revenue_events', 'creator_id'],
            ['creator_earnings', 'creator_id'],
            ['payouts', 'creator_id'],
        ];

        foreach ($references as [$table, $column]) {
            if (DB::table($table)->where($column, $user->id)->exists()) {
                return true;
            }
        }

        return DB::table('wallets')
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query
                ->where('premium_balance', '<>', 0)
                ->orWhere('reward_balance', '<>', 0))
            ->exists()
            || DB::table('creator_wallets')
                ->where('user_id', $user->id)
                ->where(fn ($query) => $query
                    ->where('pending_coins', '<>', 0)
                    ->orWhere('available_coins', '<>', 0)
                    ->orWhere('lifetime_coins', '<>', 0))
                ->exists();
    }
}
