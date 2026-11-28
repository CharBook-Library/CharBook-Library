<?php

namespace App\Services\Tts;

/**
 * Resultado de una síntesis. Value object inmutable.
 *
 * `audio` son los BYTES del audio (se guardan en storage de objetos, NUNCA como
 * blob en la BD). `speechMarks` son los timestamps opcionales para sincronizar
 * el resaltado; si el proveedor no los devuelve, queda null y el cliente cae a
 * estimación (el diseño NO promete sincronización perfecta sin timestamps).
 *
 * @phpstan-type SpeechMark array{type:string, start_ms:int, end_ms:int, value?:string, segment_id?:string}
 */
final class TtsResult
{
    /**
     * @param  array<int,array<string,mixed>>|null  $speechMarks
     */
    public function __construct(
        public readonly string $audio,
        public readonly string $mime,
        public readonly int $durationMs,
        public readonly int $charactersBilled,
        public readonly float $costUsd,
        public readonly ?array $speechMarks = null,
    ) {}

    public function bytes(): int
    {
        return strlen($this->audio);
    }
}
