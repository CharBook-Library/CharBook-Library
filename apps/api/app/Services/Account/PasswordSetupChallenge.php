<?php

namespace App\Services\Account;

use App\Exceptions\TooManyPasswordCodesException;
use App\Models\User;
use App\Notifications\SetPasswordCodeNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Verificación fuerte para ESTABLECER una contraseña en una cuenta que no tiene
 * credencial local (cuentas creadas con Google).
 *
 * Por qué existe: una sesión bearer NO puede bastar para crear una credencial
 * permanente. Si bastara, un token robado se convertiría en una contraseña que
 * sobrevive a la revocación de sesiones — es decir, persistencia de toma de
 * cuenta. Por eso se exige una prueba de identidad FUERA de la sesión actual:
 * un código enviado al correo ya confirmado de la cuenta.
 *
 * Propiedades del código (todas obligatorias por diseño):
 *  - un solo uso: se borra en cuanto se valida correctamente;
 *  - expiración corta (10 min);
 *  - almacenado hasheado (bcrypt), nunca en claro ni en logs;
 *  - tope de intentos (5) — al superarlo el código se invalida por completo;
 *  - rate limit de envíos (3 por ventana) para no poder inundar el correo.
 */
class PasswordSetupChallenge
{
    public const TTL_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    private const MAX_SENDS = 3;

    /**
     * Envía un código al correo confirmado de la cuenta.
     *
     * @return array{expires_in_minutes:int, retry_after_seconds:int}
     *
     * @throws ValidationException si la cuenta no puede recibirlo o hay abuso.
     */
    public function send(User $user): array
    {
        // Sin correo confirmado no hay canal de confianza: fail-closed.
        if (! $user->email_verified_at) {
            throw ValidationException::withMessages([
                'email' => ['Confirma tu correo antes de crear una contraseña.'],
            ]);
        }

        $rateKey = $this->rateLimitKey($user);
        if (RateLimiter::tooManyAttempts($rateKey, self::MAX_SENDS)) {
            // Los segundos salen del limitador, no de un texto: el cliente los
            // lee del campo `retry_after_seconds` sin parsear el mensaje.
            throw new TooManyPasswordCodesException(RateLimiter::availableIn($rateKey));
        }

        $code = (string) random_int(100000, 999999);

        // Un solo código vigente a la vez: emitir uno nuevo invalida el anterior.
        cache()->put($this->cacheKey($user), Hash::make($code), now()->addMinutes(self::TTL_MINUTES));
        cache()->forget($this->attemptsKey($user));
        RateLimiter::hit($rateKey, self::TTL_MINUTES * 60);

        try {
            $user->notify(new SetPasswordCodeNotification($code, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            // Si no se pudo entregar, el código no debe quedar utilizable.
            cache()->forget($this->cacheKey($user));
            Log::channel('security')->warning('No se pudo enviar el código para crear contraseña.', [
                'user_id' => $user->id,
                'exception' => $e::class,
            ]);
            throw ValidationException::withMessages([
                'email' => ['No pudimos enviar el código. Inténtalo de nuevo más tarde.'],
            ]);
        }

        return [
            'expires_in_minutes' => self::TTL_MINUTES,
            'retry_after_seconds' => $this->retryAfterSeconds($rateKey),
        ];
    }

    /**
     * Segundos que faltan para poder pedir OTRO código, según la política REAL
     * del limitador (self::MAX_SENDS envíos por ventana). Mientras queden envíos
     * disponibles vale 0: el servidor no impone espera y decir lo contrario
     * sería inventar una política.
     *
     * OJO: esto NO es el TTL del código. Son dos relojes distintos — uno mide
     * cuándo caduca el código vigente, el otro cuándo se puede pedir uno nuevo.
     */
    private function retryAfterSeconds(string $rateKey): int
    {
        return RateLimiter::remaining($rateKey, self::MAX_SENDS) > 0
            ? 0
            : RateLimiter::availableIn($rateKey);
    }

    /**
     * Valida el código. Devuelve true SOLO una vez por código emitido.
     * Cada fallo consume un intento; agotados, el código se invalida entero
     * (evita fuerza bruta sobre 6 dígitos dentro de la ventana de validez).
     */
    public function verify(User $user, string $code): bool
    {
        $key = $this->cacheKey($user);
        $stored = cache()->get($key);

        if (! is_string($stored) || $stored === '') {
            return false;
        }

        if (Hash::check($code, $stored)) {
            // Un solo uso: el código muere aquí, incluso si algo falla después.
            cache()->forget($key);
            cache()->forget($this->attemptsKey($user));

            return true;
        }

        $attempts = (int) cache()->get($this->attemptsKey($user), 0) + 1;
        if ($attempts >= self::MAX_ATTEMPTS) {
            cache()->forget($key);
            cache()->forget($this->attemptsKey($user));
            Log::channel('security')->warning('Código para crear contraseña invalidado por exceso de intentos.', [
                'user_id' => $user->id,
            ]);

            return false;
        }

        cache()->put($this->attemptsKey($user), $attempts, now()->addMinutes(self::TTL_MINUTES));

        return false;
    }

    private function cacheKey(User $user): string
    {
        return "password_setup:{$user->id}";
    }

    private function attemptsKey(User $user): string
    {
        return "password_setup:{$user->id}:attempts";
    }

    private function rateLimitKey(User $user): string
    {
        return "password_setup_send:{$user->id}";
    }
}
