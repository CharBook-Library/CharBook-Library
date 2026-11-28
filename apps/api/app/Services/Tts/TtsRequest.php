<?php

namespace App\Services\Tts;

/**
 * Petición de síntesis de un fragmento. Value object inmutable.
 *
 * El `text` debe llegar YA LIMPIO (sin HTML, notas, etc. — ver el limpiador de
 * texto del diseño) pero conservando su relación con el texto del lector vía
 * `segmentId` para el resaltado sincronizado.
 *
 * El `contentHash` es la clave de deduplicación: mismo (texto normalizado + voz
 * + idioma + formato + velocidad) ⇒ mismo audio ⇒ no se regenera ni se cobra.
 */
final class TtsRequest
{
    public function __construct(
        public readonly string $text,
        public readonly string $voice,
        public readonly string $language,
        public readonly string $format = 'mp3',
        public readonly float $speed = 1.0,
        public readonly ?string $segmentId = null,
    ) {}

    public function characters(): int
    {
        return mb_strlen($this->text);
    }

    /**
     * Hash de deduplicación (texto normalizado + parámetros que cambian el audio).
     * La velocidad NO entra si se ajusta en reproducción (cliente); entra si el
     * proveedor la hornea en el audio. Aquí se incluye por seguridad.
     */
    public function contentHash(): string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $this->text) ?? $this->text);

        return hash('sha256', implode('|', [
            $normalized,
            $this->voice,
            $this->language,
            $this->format,
            (string) $this->speed,
        ]));
    }
}
