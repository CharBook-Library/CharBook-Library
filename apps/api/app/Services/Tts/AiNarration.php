<?php

namespace App\Services\Tts;

use App\Contracts\TtsProvider;

/**
 * Única fuente de verdad para "¿la narración IA está operativa?".
 *
 * Fail-closed por diseño (mismo criterio que App\Support\Passkeys): se exigen
 * DOS condiciones y ninguna basta por sí sola —
 *   1) que el proveedor TTS enlazado sea REAL (no NullTtsProvider), y
 *   2) que el interruptor operativo TTS_ENABLED esté activado.
 *
 * Hoy solo hay NullTtsProvider, así que esto devuelve false SIEMPRE, incluso con
 * TTS_ENABLED=true. Conectar un proveedor real requiere decisiones de producto,
 * costos y derechos aún pendientes (ver docs/AI_NARRATION_ARCHITECTURE.md).
 */
final class AiNarration
{
    public static function operational(): bool
    {
        if (! (bool) config('tts.enabled', false)) {
            return false;
        }

        $provider = app(TtsProvider::class);

        return ! ($provider instanceof NullTtsProvider);
    }
}
