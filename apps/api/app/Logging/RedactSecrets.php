<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * Tap de Monolog: redacta secretos de TODO registro antes de escribirlo.
 *
 * Última línea de defensa — aunque un desarrollador loguee por error un
 * payload con contraseñas, tokens o claves, el archivo nunca los contiene.
 * Complementa (no sustituye) la sanitización específica de AuditLogger y
 * HealthCheckService.
 *
 * Cubre mensaje y contexto (recursivo):
 *  - claves sensibles por NOMBRE (password, token, secret, api_key, cookie…);
 *  - patrones por VALOR (Bearer …, sk_live_…, URLs con password=…).
 */
class RedactSecrets
{
    private const MAX_CONTEXT_DEPTH = 12;

    private const MAX_THROWABLE_DEPTH = 5;

    /** Claves de contexto cuyo valor jamás se escribe. */
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password', 'new_password',
        'token', 'access_token', 'refresh_token', 'api_key', 'apikey',
        'secret', 'client_secret', 'webhook_secret', 'private_key',
        'authorization', 'cookie', 'set-cookie', 'remember_token', 'session_id',
    ];

    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(function (LogRecord $record): LogRecord {
                return $record->with(
                    message: self::redactString($record->message),
                    context: self::redactArray($record->context),
                );
            });
        }
    }

    /** @param array<mixed> $data */
    public static function redactArray(array $data): array
    {
        return self::redactArrayRecursive($data, 0, new \SplObjectStorage);
    }

    /** @param array<mixed> $data */
    private static function redactArrayRecursive(array $data, int $depth, \SplObjectStorage $seen): array
    {
        if ($depth >= self::MAX_CONTEXT_DEPTH) {
            return ['[PROFUNDIDAD_LIMITADA]'];
        }

        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $clean[$key] = '[REDACTADO]';

                continue;
            }
            $clean[$key] = self::redactValue($value, $depth + 1, $seen);
        }

        return $clean;
    }

    private static function redactValue(mixed $value, int $depth, \SplObjectStorage $seen): mixed
    {
        if (is_string($value)) {
            return self::redactString($value);
        }
        if (is_array($value)) {
            return self::redactArrayRecursive($value, $depth, $seen);
        }
        if ($value instanceof \Throwable) {
            return self::safeThrowable($value, 0, $depth, $seen);
        }
        if (is_object($value)) {
            return self::safeObject($value, $depth, $seen);
        }

        return $value;
    }

    /** @return array<string,mixed> */
    private static function safeThrowable(
        \Throwable $throwable,
        int $throwableDepth,
        int $contextDepth,
        \SplObjectStorage $seen,
    ): array {
        if ($throwableDepth >= self::MAX_THROWABLE_DEPTH) {
            return [
                'type' => 'throwable',
                'class' => $throwable::class,
                'truncated' => true,
            ];
        }
        if ($seen->contains($throwable)) {
            return [
                'type' => 'throwable',
                'class' => $throwable::class,
                'reference' => true,
            ];
        }
        $seen->attach($throwable);

        $safe = [
            'type' => 'throwable',
            'class' => $throwable::class,
            'code' => $throwable->getCode(),
            'message' => self::redactString($throwable->getMessage()),
            'file' => self::redactString($throwable->getFile()),
            'line' => $throwable->getLine(),
            'trace' => self::safeTrace($throwable->getTrace()),
        ];

        $properties = get_object_vars($throwable);
        if ($properties !== []) {
            $safe['properties'] = self::redactArrayRecursive($properties, $contextDepth + 1, $seen);
        }

        $previous = $throwable->getPrevious();
        if ($previous !== null) {
            $safe['previous'] = self::safeThrowable(
                $previous,
                $throwableDepth + 1,
                $contextDepth + 1,
                $seen,
            );
        }

        return $safe;
    }

    /** @return array<int,array<string,int|string>> */
    private static function safeTrace(array $trace): array
    {
        $safe = [];
        foreach ($trace as $frame) {
            $clean = [];
            foreach (['file', 'class', 'type', 'function'] as $key) {
                if (isset($frame[$key]) && is_string($frame[$key])) {
                    $clean[$key] = self::redactString($frame[$key]);
                }
            }
            if (isset($frame['line'])) {
                $clean['line'] = (int) $frame['line'];
            }
            if (array_key_exists('args', $frame)) {
                $clean['args'] = '[OMITIDOS]';
            }
            $safe[] = $clean;
        }

        return $safe;
    }

    /** @return array<string,mixed> */
    private static function safeObject(object $object, int $depth, \SplObjectStorage $seen): array
    {
        if ($seen->contains($object)) {
            return [
                'type' => 'object',
                'class' => $object::class,
                'reference' => true,
            ];
        }
        if ($depth >= self::MAX_CONTEXT_DEPTH) {
            return [
                'type' => 'object',
                'class' => $object::class,
                'truncated' => true,
            ];
        }
        $seen->attach($object);

        return [
            'type' => 'object',
            'class' => $object::class,
            'properties' => self::redactArrayRecursive(get_object_vars($object), $depth + 1, $seen),
        ];
    }

    public static function redactString(string $value): string
    {
        // Claves Stripe (live/test), tokens Bearer y pares clave=valor sensibles.
        $value = preg_replace('/(sk|pk|rk)_(live|test)_[A-Za-z0-9]{8,}/', '$1_$2_[REDACTADO]', $value);
        $value = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]{8,}/i', '$1[REDACTADO]', $value);
        $value = preg_replace(
            '/\b(password|passwd|pwd|client_secret|webhook_secret|secret|token|authorization|api_key|apikey|cookie|set-cookie|key)(["\']?\s*[=:]\s*["\']?)[^\s&"\',;]{4,}/i',
            '$1$2[REDACTADO]',
            $value
        );

        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($lower === $sensitive || str_contains($lower, $sensitive)) {
                return true;
            }
        }

        return false;
    }
}
