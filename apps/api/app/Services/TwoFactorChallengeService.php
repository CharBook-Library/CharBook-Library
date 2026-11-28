<?php

namespace App\Services;

use App\Models\User;
use App\Support\Passkeys;
use DateTimeInterface;
use Illuminate\Support\Str;

class TwoFactorChallengeService
{
    /** @return array{two_factor_required:true, challenge:string, methods:array<int, string>} */
    public function create(User $user, ?DateTimeInterface $tokenExpiresAt = null): array
    {
        $challenge = Str::random(40);
        $challengeExpiresAt = now()->addMinutes(10);
        cache()->put("2fa_challenge:{$challenge}", $user->id, $challengeExpiresAt);

        if ($tokenExpiresAt !== null) {
            cache()->put(
                "2fa_token_expires_at:{$challenge}",
                $tokenExpiresAt->getTimestamp(),
                $challengeExpiresAt,
            );
        }

        $methods = collect($user->two_factor_methods ?? ['email']);
        if (! Passkeys::operational()) {
            $methods = $methods->reject(fn ($method) => $method === 'passkey')->values();
            if ($methods->isEmpty()) {
                $methods = collect(['email']);
            }
        }

        return [
            'two_factor_required' => true,
            'challenge' => $challenge,
            'methods' => $methods->all(),
        ];
    }
}
