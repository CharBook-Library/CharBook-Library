<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $apiPerMinute = app()->environment('loadtest')
            ? max(60, (int) config('loadtest.api_rate_limit', 100000))
            : 60;

        // ===== API general (público) =====
        // 60 requests/minuto por IP — suficiente para navegación normal
        RateLimiter::for('api', function (Request $request) use ($apiPerMinute) {
            $userId = $request->user()?->id;
            if ($userId) {
                return Limit::perMinute($apiPerMinute)->by($userId);
            }

            $ssrClient = $this->trustedSsrClient($request);
            if ($ssrClient === null) {
                return Limit::perMinute($apiPerMinute)->by($request->ip());
            }

            $global = Limit::perMinute(max($apiPerMinute, (int) config('services.ssr.global_per_minute', 3000)))
                ->by('ssr-global');

            return $ssrClient === ''
                ? $global
                : [Limit::perMinute($apiPerMinute)->by('ssr-client:'.$ssrClient), $global];
        });

        // ===== Búsqueda instantánea (más permisivo, es alta frecuencia) =====
        RateLimiter::for('search', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        // ===== Lookup metadata (Google Books / Open Library) =====
        // Restrictivo: cada lookup llama APIs externas
        RateLimiter::for('lookup', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        // ===== Auth-sensible (login, OAuth) =====
        RateLimiter::for('auth', function (Request $request) {
            $limits = [
                Limit::perMinute(10)->by('auth-ip:'.($request->ip() ?: 'unknown')),
            ];

            $email = mb_strtolower(trim((string) $request->input('email', '')));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $limits[] = Limit::perMinute(5)->by('auth-email:'.hash('sha256', $email));
            }

            return $limits;
        });

        // ===== Mutaciones del usuario (reviews, favoritos) =====
        RateLimiter::for('user-mutations', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('ai-summaries', function (Request $request) {
            return Limit::perMinute(40)->by('ai-summaries:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('downloads', function (Request $request) {
            return Limit::perMinute(10)->by('downloads:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('downloads-status', function (Request $request) {
            return Limit::perMinute(90)->by('downloads-status:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('downloads-file', function (Request $request) {
            return Limit::perMinute(20)->by('downloads-file:'.$request->ip());
        });

        RateLimiter::for('cookie-consents', function (Request $request) {
            return [
                Limit::perMinute(60)->by('cookie-consent-ip:'.$request->ip()),
                Limit::perMinute(10)->by('cookie-consent-id:'.sha1(mb_substr((string) $request->input('consent_id', ''), 0, 64))),
            ];
        });

        RateLimiter::for('copyright-notices', function (Request $request) {
            return Limit::perHour(5)->by('copyright-notice:'.$request->ip());
        });

        RateLimiter::for('copyright-counters', function (Request $request) {
            return Limit::perHour(5)->by('copyright-counter:'.$request->ip());
        });

        RateLimiter::for('consent-verify', function (Request $request) {
            return Limit::perMinute(6)->by('consent-verify:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('identity-webhooks', function (Request $request) {
            return Limit::perMinute(120)->by('identity-webhooks:'.$request->ip());
        });

        if (app()->environment('loadtest')) {
            RateLimiter::for('loadtest-errors', function (Request $request) {
                return Limit::perMinute(5)->by($request->ip());
            });
        }
    }

    private function trustedSsrClient(Request $request): ?string
    {
        $secret = (string) config('services.ssr.key', '');
        $provided = (string) $request->header('X-SSR-Key', '');

        if (strlen($secret) < 32 || $provided === '' || ! hash_equals($secret, $provided)) {
            return null;
        }

        $clientIp = trim((string) $request->header('X-SSR-Client-IP', ''));

        return filter_var($clientIp, FILTER_VALIDATE_IP) !== false ? $clientIp : '';
    }
}
