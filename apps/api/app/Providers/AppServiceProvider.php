<?php

namespace App\Providers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /** Cache key del heartbeat del worker de colas (lo lee el panel de salud). */
    public const WORKER_HEARTBEAT_KEY = 'health:worker_heartbeat';

    /** Cache key actualizada por cada tick real del scheduler. */
    public const SCHEDULER_HEARTBEAT_KEY = 'health:scheduler_heartbeat';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Proveedor de narración IA (TTS): desacoplado y FAIL-CLOSED. Se resuelve
        // por config/tts.php; hoy solo existe NullTtsProvider (inerte). Un proveedor
        // real se enchufa aquí sin tocar el resto del sistema (jobs, dedup, storage).
        $this->app->singleton(\App\Contracts\TtsProvider::class, function () {
            return match ((string) config('tts.provider', 'null')) {
                // 'openai' => new \App\Services\Tts\Providers\OpenAiTtsProvider(...),
                // 'elevenlabs' => new \App\Services\Tts\Providers\ElevenLabsTtsProvider(...),
                default => new \App\Services\Tts\NullTtsProvider(),
            };
        });

        $this->app->singleton(\App\Contracts\SummaryProvider::class, function () {
            $anthropicKey = (string) config('ai.providers.anthropic.key', '');
            $geminiKey = (string) config('ai.providers.gemini.key', '');
            $maxOutputTokens = (int) config('ai.summaries.max_output_tokens', 2048);

            $claude = $anthropicKey === '' ? null : new \App\Services\Summaries\AnthropicSummaryProvider(
                apiKey: $anthropicKey,
                model: (string) config('ai.summaries.model', 'claude-haiku-5-5'),
                effort: (string) config('ai.summaries.effort', 'low'),
                maxOutputTokens: $maxOutputTokens,
            );
            $gemini = $geminiKey === '' ? null : new \App\Services\Summaries\GeminiSummaryProvider(
                apiKey: $geminiKey,
                model: (string) config('ai.providers.gemini.model', 'gemini-3.5-flash-lite'),
                maxOutputTokens: $maxOutputTokens,
                thinkingLevel: config('ai.providers.gemini.thinking_level'),
            );

            return match (true) {
                config('ai.summaries.provider') === 'cooperative' && ($claude !== null || $gemini !== null) => new \App\Services\Summaries\CooperativeSummaryProvider(
                    free: $gemini,
                    paid: $claude,
                    freeScope: config('ai.summaries.free_scope') === 'all' ? 'all' : 'catalog',
                    paidDailyTokens: max(0, (int) config('ai.summaries.paid_daily_tokens', 0)),
                    cooldownSeconds: max(60, (int) config('ai.summaries.cooldown_seconds', 600)),
                ),
                config('ai.summaries.provider') === 'anthropic' && $claude !== null => $claude,
                default => new \App\Services\Summaries\NullSummaryProvider(),
            };
        });

        // Verificador SSV de anuncios recompensados: mismo patrón FAIL-CLOSED.
        // El callback SSV es servidor-a-servidor y viene firmado por el proveedor;
        // sin verificar esa firma, cualquiera cobra la recompensa sin ver el
        // anuncio. Hoy solo existe NullAdSsvVerifier (inerte): en producción
        // ninguna confirmación se acredita hasta enlazar aquí un verificador real
        // (p. ej. AdMob ECDSA), sin tocar el resto del sistema.
        $this->app->singleton(\App\Contracts\AdSsvVerifier::class, function () {
            return match ((string) config('services.ads.ssv_provider', 'null')) {
                // 'admob' => new \App\Services\Ads\AdMobSsvVerifier(...),
                default => new \App\Services\Ads\NullAdSsvVerifier(),
            };
        });

        $this->app->bind(\App\Services\Identity\IdentityProviders::class, function () {
            $available = [
                'didit' => fn () => new \App\Services\Identity\DiditIdentityProvider(
                    config('services.didit.api_key'),
                    config('services.didit.webhook_secret'),
                    config('services.didit.workflow_id'),
                    (int) config('services.didit.monthly_cap', 30),
                ),
                'shufti' => fn () => new \App\Services\Identity\ShuftiIdentityProvider(
                    config('services.shufti.client_id'),
                    config('services.shufti.secret_key'),
                    (int) config('services.shufti.monthly_cap', 10),
                ),
            ];

            return new \App\Services\Identity\IdentityProviders(
                array_map(fn (callable $make) => $make(), array_values($available)),
                (array) config('services.identity.order', ['didit', 'shufti']),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Heartbeat del worker de colas: Queue::looping se dispara en cada
        // iteración del loop del worker (incluso sin jobs), así el panel de
        // salud sabe si hay un worker VIVO y no solo si hay jobs fallidos.
        // Escritura perezosa (máx. 1 vez cada 30 s) para no castigar la cache.
        Queue::looping(function () {
            try {
                $last = (int) Cache::get(self::WORKER_HEARTBEAT_KEY, 0);
                if (now()->timestamp - $last > 30) {
                    Cache::put(self::WORKER_HEARTBEAT_KEY, now()->timestamp, 3600);
                }
            } catch (\Throwable) {
                // El monitoreo jamás debe tumbar al worker.
            }
        });
    }
}
