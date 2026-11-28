<?php

namespace App\Services\Account;

use App\Exceptions\EmailVerificationThrottledException;
use App\Models\User;
use App\Notifications\VerifyEmailCodeNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class EmailVerificationChallenge
{
    public const TTL_MINUTES = 30;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const MAX_SENDS_PER_HOUR = 5;

    public const MAX_SENDS_PER_DAY = 10;

    public const MAX_ATTEMPTS = 5;

    public function status(User $user): array
    {
        if ($user->email_verified_at) {
            return [
                'is_email_verified' => true,
                'code_active' => false,
                'expires_in_seconds' => 0,
                'retry_after_seconds' => 0,
                'sends_remaining' => 0,
            ];
        }

        $active = $this->hasActiveCode($user);

        return [
            'is_email_verified' => false,
            'code_active' => $active,
            'expires_in_seconds' => $active ? $this->expiresInSeconds($user) : 0,
            'retry_after_seconds' => $this->retryAfterSeconds($user),
            'sends_remaining' => $this->sendsRemaining($user),
        ];
    }

    public function send(User $user): array
    {
        $capWait = $this->capWaitSeconds($user);
        if ($capWait > 0) {
            throw new EmailVerificationThrottledException(
                max($capWait, $this->cooldownWaitSeconds($user)),
                $this->sendsRemaining($user),
            );
        }

        $cooldownKey = $this->cooldownKey($user);
        if (RateLimiter::hit($cooldownKey, self::RESEND_COOLDOWN_SECONDS) > 1) {
            throw new EmailVerificationThrottledException(
                max(1, RateLimiter::availableIn($cooldownKey)),
                $this->sendsRemaining($user),
            );
        }

        RateLimiter::hit($this->hourlyKey($user), 3600);
        RateLimiter::hit($this->dailyKey($user), 86400);

        $code = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        cache()->put($this->codeKey($user), Hash::make($code), $expiresAt);
        cache()->put($this->expiresKey($user), $expiresAt->getTimestamp(), $expiresAt);
        RateLimiter::clear($this->attemptsKey($user));

        try {
            $user->notify(new VerifyEmailCodeNotification($code, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            $this->discardCode($user);
            Log::channel('security')->warning('No se pudo enviar el código de verificación de correo.', [
                'user_id' => $user->id,
                'exception' => $e::class,
            ]);

            throw ValidationException::withMessages([
                'email' => ['No pudimos enviar el código. Inténtalo de nuevo en unos minutos.'],
            ]);
        }

        return $this->status($user);
    }

    public function verify(User $user, string $code): bool
    {
        $stored = cache()->get($this->codeKey($user));
        if (! is_string($stored) || $stored === '') {
            return false;
        }

        $attemptsKey = $this->attemptsKey($user);
        $attempts = RateLimiter::hit($attemptsKey, self::TTL_MINUTES * 60);
        if ($attempts > self::MAX_ATTEMPTS) {
            $this->discardCode($user);

            return false;
        }

        if (Hash::check($code, $stored)) {
            $this->discardCode($user);
            RateLimiter::clear($attemptsKey);

            return true;
        }

        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->discardCode($user);
            Log::channel('security')->warning('Código de verificación de correo invalidado por exceso de intentos.', [
                'user_id' => $user->id,
            ]);
        }

        return false;
    }

    private function hasActiveCode(User $user): bool
    {
        $stored = cache()->get($this->codeKey($user));

        return is_string($stored) && $stored !== '';
    }

    private function expiresInSeconds(User $user): int
    {
        $expiresAt = cache()->get($this->expiresKey($user));

        return is_numeric($expiresAt) ? max(0, (int) $expiresAt - now()->getTimestamp()) : 0;
    }

    private function retryAfterSeconds(User $user): int
    {
        return max($this->cooldownWaitSeconds($user), $this->capWaitSeconds($user));
    }

    private function cooldownWaitSeconds(User $user): int
    {
        $key = $this->cooldownKey($user);

        return RateLimiter::tooManyAttempts($key, 1) ? RateLimiter::availableIn($key) : 0;
    }

    private function capWaitSeconds(User $user): int
    {
        $limits = [
            [$this->hourlyKey($user), self::MAX_SENDS_PER_HOUR],
            [$this->dailyKey($user), self::MAX_SENDS_PER_DAY],
        ];

        $wait = 0;
        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        return $wait;
    }

    private function sendsRemaining(User $user): int
    {
        return max(0, min(
            RateLimiter::remaining($this->hourlyKey($user), self::MAX_SENDS_PER_HOUR),
            RateLimiter::remaining($this->dailyKey($user), self::MAX_SENDS_PER_DAY),
        ));
    }

    private function discardCode(User $user): void
    {
        cache()->forget($this->codeKey($user));
        cache()->forget($this->expiresKey($user));
    }

    private function codeKey(User $user): string
    {
        return "email_verify:{$user->id}";
    }

    private function expiresKey(User $user): string
    {
        return "email_verify:{$user->id}:expires_at";
    }

    private function attemptsKey(User $user): string
    {
        return "email_verify_attempts:{$user->id}";
    }

    private function cooldownKey(User $user): string
    {
        return "email_verify_send_cooldown:{$user->id}";
    }

    private function hourlyKey(User $user): string
    {
        return "email_verify_send_hour:{$user->id}";
    }

    private function dailyKey(User $user): string
    {
        return "email_verify_send_day:{$user->id}";
    }
}
