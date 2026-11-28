<?php

namespace Tests\Feature;

use App\Contracts\TtsProvider;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\Tts\AiNarration;
use App\Services\Tts\NullTtsProvider;
use App\Services\Tts\TtsException;
use App\Services\Tts\TtsRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fase 8 — Arquitectura de narración IA PREPARADA pero fail-closed.
 *
 * No hay proveedor real ni generación: solo se valida que la abstracción está
 * enchufada, que NO puede ejecutarse sin decisiones pendientes, y que el gating
 * Premium existente se conserva (sin duplicar).
 */
class AiNarrationScaffoldingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_provider_is_the_null_fail_closed_provider(): void
    {
        $this->assertInstanceOf(NullTtsProvider::class, app(TtsProvider::class));
    }

    public function test_null_provider_refuses_to_synthesize(): void
    {
        $this->expectException(TtsException::class);
        app(TtsProvider::class)->synthesize(
            new TtsRequest('hola mundo', 'calida', 'es')
        );
    }

    public function test_ai_narration_is_not_operational_even_with_flag_on(): void
    {
        // Ni siquiera con el interruptor activo: falta un proveedor REAL enlazado.
        config(['tts.enabled' => true, 'tts.provider' => 'null']);
        $this->assertFalse(AiNarration::operational());

        // Por defecto (sin flag) también inerte.
        config(['tts.enabled' => false]);
        $this->assertFalse(AiNarration::operational());
    }

    public function test_content_hash_dedupes_identical_text_voice_language(): void
    {
        $a = new TtsRequest("  Hola   mundo\n", 'calida', 'es');
        $b = new TtsRequest('Hola mundo', 'calida', 'es');
        $c = new TtsRequest('Hola mundo', 'grave', 'es'); // otra voz

        $this->assertSame($a->contentHash(), $b->contentHash()); // normaliza espacios
        $this->assertNotSame($a->contentHash(), $c->contentHash()); // voz distinta ⇒ otro audio
        $this->assertSame(10, $b->characters());
    }

    public function test_premium_gating_for_ai_features_is_defined_and_plus_only(): void
    {
        $free = User::factory()->create();

        // Las features de IA existen y exigen premium_plus (no las duplico).
        $this->assertFalse(Entitlements::can($free, 'ai_audiobooks'));
        $this->assertFalse(Entitlements::can($free, 'ai_voices'));
        $this->assertSame('premium_plus', Entitlements::FEATURES['ai_audiobooks']);
        $this->assertContains('ai_audiobooks', Entitlements::COMING_SOON);
    }

    public function test_cost_control_config_defaults_are_safe(): void
    {
        // Feature apagada y sin proveedor por defecto.
        $this->assertFalse((bool) config('tts.enabled'));
        $this->assertSame('null', config('tts.provider'));
        // Free/Premium sin cuota; Plus con cuota acotada.
        $this->assertSame(0, config('tts.quotas.monthly_chars.free'));
        $this->assertSame(0, config('tts.quotas.monthly_chars.premium'));
        $this->assertGreaterThan(0, config('tts.quotas.monthly_chars.premium_plus'));
        // Presupuesto y circuit breaker presentes.
        $this->assertGreaterThan(0, config('tts.budget.per_user_usd_monthly'));
        $this->assertGreaterThan(0, config('tts.budget.circuit_breaker_failures'));
    }
}
