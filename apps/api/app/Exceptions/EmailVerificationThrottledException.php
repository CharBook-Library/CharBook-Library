<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificationThrottledException extends \RuntimeException implements ShouldntReport
{
    public function __construct(
        public readonly int $retryAfterSeconds,
        public readonly int $sendsRemaining,
    ) {
        parent::__construct('Demasiados códigos de verificación solicitados.');
    }

    public function render(Request $request): JsonResponse
    {
        $wait = self::humanWait($this->retryAfterSeconds);

        $message = $this->sendsRemaining > 0
            ? "Espera {$wait} para pedir otro código."
            : "Alcanzaste el límite de códigos por ahora. Podrás pedir otro en {$wait}.";

        return response()->json([
            'message' => $message,
            'retry_after_seconds' => $this->retryAfterSeconds,
            'sends_remaining' => $this->sendsRemaining,
        ], 429, ['Retry-After' => (string) $this->retryAfterSeconds]);
    }

    public static function humanWait(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds === 1 ? '1 segundo' : "{$seconds} segundos";
        }

        if ($seconds < 3600) {
            $minutes = (int) ceil($seconds / 60);

            return $minutes === 1 ? '1 minuto' : "{$minutes} minutos";
        }

        $hours = intdiv($seconds, 3600);
        $minutes = (int) ceil(($seconds % 3600) / 60);
        if ($minutes === 60) {
            $hours++;
            $minutes = 0;
        }

        $label = $hours === 1 ? '1 hora' : "{$hours} horas";
        if ($minutes === 0) {
            return $label;
        }

        return $label.($minutes === 1 ? ' y 1 minuto' : " y {$minutes} minutos");
    }
}
