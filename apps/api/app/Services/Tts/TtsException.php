<?php

namespace App\Services\Tts;

/**
 * Error de un proveedor TTS. Los jobs la capturan para reintentar con backoff
 * o abrir el circuit breaker. Su mensaje NUNCA debe incluir el texto del libro
 * ni la clave del proveedor (se registra saneado en el canal de logs).
 */
class TtsException extends \RuntimeException
{
    public function __construct(
        string $message = 'La narración IA no está disponible.',
        public readonly bool $retryable = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
