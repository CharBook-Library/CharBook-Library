<?php

namespace App\Services\Tts;

use App\Contracts\TtsProvider;

/**
 * Proveedor TTS por defecto: NO genera nada (fail-closed).
 *
 * Mientras no se decidan proveedor, costos y derechos, la narración IA no debe
 * poder ejecutarse. Este proveedor deja la arquitectura enchufada pero inerte:
 * cualquier intento de sintetizar lanza TtsException. Igual filosofía que las
 * passkeys deshabilitadas — una variable de entorno por sí sola no reactiva un
 * flujo con costo real sin implementación probada.
 */
class NullTtsProvider implements TtsProvider
{
    public function name(): string
    {
        return 'null';
    }

    public function supportsTimestamps(): bool
    {
        return false;
    }

    public function estimateCostUsd(int $characters): float
    {
        return 0.0;
    }

    public function synthesize(TtsRequest $request): TtsResult
    {
        throw new TtsException(
            'La narración IA aún no está disponible: no hay proveedor TTS configurado.',
            retryable: false,
        );
    }
}
