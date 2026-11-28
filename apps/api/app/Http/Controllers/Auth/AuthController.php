<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\PasswordResetCodeNotification;
use App\Services\Account\EmailVerificationChallenge;
use App\Services\AccountStatusService;
use App\Services\Legal\LegalConsentService;
use App\Services\TwoFactorChallengeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Registro / Login / Recuperación con email + password (sin OAuth).
 * Compatible con el flujo Google existente — solo añade vía credenciales.
 */
class AuthController extends Controller
{
    public function __construct(
        private readonly AccountStatusService $accountStatus,
        private readonly TwoFactorChallengeService $twoFactorChallenges,
    ) {}

    /** POST /api/auth/register */
    public function register(Request $request, EmailVerificationChallenge $emailVerification, LegalConsentService $consents): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'min:2'],
            'username' => ['nullable', 'string', 'max:30', 'regex:/^[a-z0-9_]+$/i', 'unique:users,username'],
            'email' => ['required', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
            'accept_terms' => ['accepted'],
            'acknowledge_privacy' => ['accepted'],
            'confirm_age' => ['sometimes', 'boolean'],
            'consent_source' => ['nullable', 'string', 'in:web.register,mobile.register'],
        ], [
            'accept_terms.accepted' => 'Para crear tu cuenta acepta los Términos y Condiciones.',
            'acknowledge_privacy.accepted' => 'Para crear tu cuenta confirma que leíste el Aviso de Privacidad.',
        ]);

        $user = DB::transaction(function () use ($data, $request, $consents): User {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'username' => $data['username']
                    ?? User::generateUniqueUsername(explode('@', $data['email'])[0]),
                'is_public_profile' => true,
            ]);

            $consents->acceptForUser(
                $user,
                ['terms', 'privacy'],
                $request,
                $data['consent_source'] ?? 'api.register',
                ageConfirmed: (bool) ($data['confirm_age'] ?? false),
            );

            return $user;
        });

        // Asigna rol "reader" por defecto si existe
        if (\Spatie\Permission\Models\Role::where('name', 'reader')->exists()) {
            $user->assignRole('reader');
        }

        // Mandar email de verificación con código
        try {
            $emailVerification->send($user);
        } catch (ValidationException) {
        }

        $token = $user->createToken('charbook-web', expiresAt: now()->addHours(8))->plainTextToken;

        return response()->json([
            'data' => $this->serializeUser($user),
            'token' => $token,
            'message' => '¡Cuenta creada! Revisa tu correo para confirmar.',
        ], 201);
    }

    /** POST /api/auth/login */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            // Alimenta el detector de seguridad (ráfaga de logins fallidos).
            \App\Services\Alerts\AlertCenter::recordFailedLogin();
            throw ValidationException::withMessages([
                'email' => ['Credenciales inválidas.'],
            ]);
        }

        if ($blocked = $this->accountStatus->blockedResponse($user)) {
            return $blocked;
        }

        // Si el user tiene 2FA activo, devolvemos challenge en vez de token
        if ($user->two_factor_enabled) {
            $tokenExpiresAt = $data['remember'] ?? false
                ? now()->addDays(30)
                : now()->addHours(8);

            return response()->json($this->twoFactorChallenges->create($user, $tokenExpiresAt));
        }

        $token = $user->createToken('charbook-web', expiresAt: $data['remember'] ?? false
            ? now()->addDays(30)
            : now()->addHours(8)
        )->plainTextToken;

        return response()->json([
            'data' => $this->serializeUser($user),
            'token' => $token,
        ]);
    }

    /** POST /api/auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();
        return response()->json(['message' => 'Sesión cerrada.']);
    }

    /** POST /api/auth/forgot-password — envía email con código */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        $user = User::where('email', $request->email)->first();

        // Respuesta neutra (no revelamos si el email existe)
        if (! $user) {
            return response()->json([
                'message' => 'Si la cuenta existe, recibirás un correo con instrucciones.',
            ]);
        }

        $code = (string) random_int(100000, 999999);
        cache()->put("pwd_reset:{$user->id}", Hash::make($code), now()->addMinutes(20));

        $this->dispatchCode($user, new PasswordResetCodeNotification($code), 'reset');

        $payload = [
            'message' => 'Si la cuenta existe, recibirás un correo con instrucciones.',
        ];
        return response()->json($payload);
    }

    /** POST /api/auth/reset-password */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'size:6'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
        ]);

        $user = User::where('email', $data['email'])->first();
        $stored = $user ? cache()->get("pwd_reset:{$user->id}") : null;

        if (! $user || ! $stored || ! Hash::check($data['code'], $stored)) {
            throw ValidationException::withMessages([
                'code' => ['Código incorrecto o expirado.'],
            ]);
        }

        $user->update(['password' => Hash::make($data['password'])]);
        cache()->forget("pwd_reset:{$user->id}");
        // Invalida sesiones anteriores
        $user->tokens()->delete();

        return response()->json(['message' => 'Contraseña actualizada. Inicia sesión.']);
    }

    /** GET /api/auth/email/verification */
    public function emailVerificationStatus(Request $request, EmailVerificationChallenge $emailVerification): JsonResponse
    {
        return response()->json($emailVerification->status($request->user()));
    }

    /** POST /api/auth/email/send-verification */
    public function sendEmailVerification(Request $request, EmailVerificationChallenge $emailVerification): JsonResponse
    {
        $user = $request->user();
        if ($user->email_verified_at) {
            return response()->json(['message' => 'Tu correo ya está verificado.'] + $emailVerification->status($user));
        }

        return response()->json(['message' => 'Código enviado a tu correo.'] + $emailVerification->send($user));
    }

    /** POST /api/auth/email/verify */
    public function verifyEmail(Request $request, EmailVerificationChallenge $emailVerification): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'size:6']]);
        $user = $request->user();
        if (! $emailVerification->verify($user, $data['code'])) {
            throw ValidationException::withMessages([
                'code' => ['Código incorrecto o expirado.'],
            ]);
        }
        // forceFill: email_verified_at NO está en $fillable (a propósito), así que
        // update() lo descartaba en silencio y el correo nunca quedaba verificado.
        $user->forceFill(['email_verified_at' => now()])->save();

        return response()->json([
            'message' => 'Correo verificado.',
            'is_email_verified' => true,
        ]);
    }

    // ============ helpers ============

    /**
     * Despacha la notificación sin registrar ni devolver el código.
     */
    private function dispatchCode(User $user, $notification, string $kind): void
    {
        try {
            $user->notify($notification);
        } catch (\Throwable $e) {
            Log::channel('security')->error('No se pudo enviar un código de autenticación.', [
                'user_id' => $user->id,
                'kind' => $kind,
                'exception' => $e::class,
            ]);
        }
    }

    private function serializeUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'avatar' => $user->avatar,
            'is_email_verified' => (bool) $user->email_verified_at,
            'two_factor_enabled' => (bool) $user->two_factor_enabled,
        ];
    }
}
