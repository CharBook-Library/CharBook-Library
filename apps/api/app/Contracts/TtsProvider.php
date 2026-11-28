<?php

namespace App\Contracts;

use App\Services\Tts\TtsRequest;
use App\Services\Tts\TtsResult;

/**
 * Proveedor de Text-to-Speech (narración IA).
 *
 * Abstracción desacoplada: OpenAI, ElevenLabs, Google Cloud TTS, Azure Speech,
 * Amazon Polly o cualquier proveedor futuro implementan esta interfaz. El resto
 * del sistema (jobs, dedup, storage, cuotas) NO conoce al proveedor concreto.
 *
 * NADA de esto expone claves al cliente: el proveedor vive solo en el backend
 * y sus credenciales se leen de config/tts.php (entorno), nunca hardcodeadas.
 *
 * Estado actual (Fase 8): solo existe NullTtsProvider (fail-closed). Conectar un
 * proveedor real requiere decisiones de producto/costos/derechos aún pendientes.
 */
interface TtsProvider
{
    /** Identificador estable del proveedor (para auditoría y métricas). */
    public function name(): string;

    /** ¿El proveedor devuelve speech marks / timestamps por palabra o frase? */
    public function supportsTimestamps(): bool;

    /**
     * Estimación de costo en USD para un nº de caracteres, SIN llamar a la red.
     * Se usa para el control de presupuesto ANTES de generar (circuit breaker).
     */
    public function estimateCostUsd(int $characters): float;

    /**
     * Sintetiza un fragmento de texto ya limpio a audio.
     * Debe ser una operación acotada (un fragmento, no un libro entero) para
     * respetar los límites de caracteres del proveedor y permitir dedup por hash.
     *
     * Implementaciones reales deben: usar timeout corto, no loguear el texto
     * completo, y lanzar TtsException en fallo (para que el job reintente/abra
     * el circuit breaker).
     */
    public function synthesize(TtsRequest $request): TtsResult;
}
