<?php

namespace Tests\Feature;

use App\Logging\RedactSecrets;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Fase 5 — Logging profesional: redacción de secretos (tap de Monolog),
 * correlación por request (X-Request-Id) y canales por dominio.
 */
class LoggingTest extends TestCase
{
    // ───────────────── Redacción: claves de contexto ─────────────────

    public function test_redacts_sensitive_context_keys_recursively(): void
    {
        $clean = RedactSecrets::redactArray([
            'email' => 'user@example.test',
            'password' => 'super-secreta-123',
            'meta' => [
                'api_key' => 'abc123def456',
                'Authorization' => 'Bearer eyJhbGciOiJIUzI1NiJ9.xxx',
                'nested' => ['refresh_token' => 'zzz'],
            ],
            'count' => 5,
        ]);

        $this->assertSame('user@example.test', $clean['email']);
        $this->assertSame('[REDACTADO]', $clean['password']);
        $this->assertSame('[REDACTADO]', $clean['meta']['api_key']);
        $this->assertSame('[REDACTADO]', $clean['meta']['Authorization']);
        $this->assertSame('[REDACTADO]', $clean['meta']['nested']['refresh_token']);
        $this->assertSame(5, $clean['count']);
    }

    // ───────────────── Redacción: patrones en el mensaje ─────────────────

    public function test_redacts_secret_patterns_inside_message_strings(): void
    {
        $msg = RedactSecrets::redactString(
            'fallo con sk_live_a1B2c3D4e5F6g7H8 y header Bearer abcdef123456789 y password=hunter22'
        );

        $this->assertStringNotContainsString('a1B2c3D4e5F6g7H8', $msg);
        $this->assertStringNotContainsString('abcdef123456789', $msg);
        $this->assertStringNotContainsString('hunter22', $msg);
        $this->assertStringContainsString('sk_live_[REDACTADO]', $msg);
    }

    // ───────────────── Redacción end-to-end (tap escribiendo a archivo) ─────────────────

    public function test_tap_redacts_before_writing_to_the_log_file(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'charbook-logtest-'.uniqid().'.log';
        config([
            'logging.channels.test_redact' => [
                'driver' => 'single',
                'path' => $path,
                'level' => 'debug',
                'tap' => [RedactSecrets::class],
            ],
        ]);

        try {
            Log::channel('test_redact')->warning('login fallido password=miclave123', [
                'token' => 'tok_abc123456',
                'user' => 'lector@example.test',
            ]);

            $written = (string) file_get_contents($path);
            $this->assertStringNotContainsString('miclave123', $written);
            $this->assertStringNotContainsString('tok_abc123456', $written);
            $this->assertStringContainsString('[REDACTADO]', $written);
            $this->assertStringContainsString('lector@example.test', $written); // lo no sensible se conserva
        } finally {
            @unlink($path);
        }
    }

    public function test_tap_redacts_secrets_from_exception_context(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'charbook-exception-logtest-'.uniqid().'.log';
        config([
            'logging.channels.test_exception_redact' => [
                'driver' => 'single',
                'path' => $path,
                'level' => 'debug',
                'tap' => [RedactSecrets::class],
            ],
        ]);

        try {
            $exception = new \RuntimeException('Respuesta inválida api_key=clave_super_secreta_12345');
            Log::channel('test_exception_redact')->error('Fallo del proveedor', [
                'exception' => $exception,
            ]);

            $written = (string) file_get_contents($path);
            $this->assertStringNotContainsString('clave_super_secreta_12345', $written);
            $this->assertStringContainsString('[REDACTADO]', $written);
            $this->assertSame(
                'Respuesta inválida api_key=clave_super_secreta_12345',
                $exception->getMessage(),
            );
        } finally {
            @unlink($path);
        }
    }

    public function test_tap_redacts_bearer_token_and_previous_exception(): void
    {
        $previous = new \RuntimeException('Proveedor rechazó client_secret=previous_secret_12345', 17);
        $exception = new \RuntimeException(
            'Authorization Bearer eyJhbGciOiJIUzI1NiJ9.token_signature_123',
            42,
            $previous,
        );

        $written = $this->writeRedactedRecord(['exception' => $exception]);

        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9.token_signature_123', $written);
        $this->assertStringNotContainsString('previous_secret_12345', $written);
        $this->assertStringContainsString('[REDACTADO]', $written);
        $this->assertStringContainsString('RuntimeException', $written);
        $this->assertStringContainsString('"code":42', $written);
        $this->assertStringContainsString('"previous"', $written);
    }

    public function test_tap_preserves_safe_exception_diagnostics_and_normal_context(): void
    {
        $line = __LINE__ + 1;
        $exception = new \RuntimeException('Conexión temporal agotada', 73);

        $written = $this->writeRedactedRecord([
            'exception' => $exception,
            'book_id' => 321,
            'status' => 'retrying',
            'meta' => ['attempt' => 2],
        ]);

        $this->assertStringContainsString('RuntimeException', $written);
        $this->assertStringContainsString('Conexión temporal agotada', $written);
        $this->assertStringContainsString('LoggingTest.php', $written);
        $this->assertStringContainsString('"code":73', $written);
        $this->assertStringContainsString('"line":'.$line, $written);
        $this->assertStringContainsString('"book_id":321', $written);
        $this->assertStringContainsString('"status":"retrying"', $written);
        $this->assertStringContainsString('"attempt":2', $written);
    }

    public function test_tap_redacts_nested_throwables_without_serializing_context_objects(): void
    {
        LoggingJsonContext::$jsonSerializeCalls = 0;
        $custom = new LoggingCustomException(
            'Error personalizado sin secretos',
            19,
            null,
            ['password' => 'property_password_12345', 'note' => 'diagnostico-visible'],
        );
        $object = new LoggingJsonContext($custom, [
            'authorization' => 'Bearer object_token_123456',
        ]);
        $object->self = $object;

        $written = $this->writeRedactedRecord([
            'outer' => [
                'inner' => [
                    'failure' => new \RuntimeException('token=nested_token_12345'),
                    'container' => $object,
                ],
            ],
        ]);

        $this->assertSame(0, LoggingJsonContext::$jsonSerializeCalls);
        $this->assertStringNotContainsString('property_password_12345', $written);
        $this->assertStringNotContainsString('object_token_123456', $written);
        $this->assertStringNotContainsString('nested_token_12345', $written);
        $this->assertStringContainsString('LoggingCustomException', $written);
        $this->assertStringContainsString('diagnostico-visible', $written);
        $this->assertStringContainsString('"reference":true', $written);
    }

    public function test_tap_limits_long_previous_exception_chains(): void
    {
        $exception = new \RuntimeException('Nivel profundo token=deep_chain_secret_12345', 9);
        for ($level = 8; $level >= 1; $level--) {
            $exception = new \RuntimeException("Nivel {$level}", $level, $exception);
        }

        $written = $this->writeRedactedRecord(['exception' => $exception]);

        $this->assertStringNotContainsString('deep_chain_secret_12345', $written);
        $this->assertStringContainsString('"truncated":true', $written);
        $this->assertSame(6, substr_count($written, '"type":"throwable"'));
    }

    // ───────────────── Correlación por petición ─────────────────

    public function test_every_api_response_carries_a_unique_request_id(): void
    {
        $first = $this->getJson('/api/health');
        $second = $this->getJson('/api/health');

        $first->assertOk();
        $idA = $first->headers->get('X-Request-Id');
        $idB = $second->headers->get('X-Request-Id');

        $this->assertNotNull($idA);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            (string) $idA
        );
        $this->assertNotSame($idA, $idB); // único por petición
    }

    /** No se confía en cabeceras entrantes: el id siempre es propio. */
    public function test_incoming_request_id_header_is_not_trusted(): void
    {
        $response = $this->withHeader('X-Request-Id', 'forjado-por-cliente')
            ->getJson('/api/health');

        $this->assertNotSame('forjado-por-cliente', $response->headers->get('X-Request-Id'));
    }

    // ───────────────── Canales por dominio ─────────────────

    public function test_domain_channels_are_configured_as_stacks_with_retention(): void
    {
        foreach (['security', 'payments', 'workers', 'integrations'] as $channel) {
            $this->assertSame('stack', config("logging.channels.{$channel}.driver"), $channel);
            $this->assertContains('single', config("logging.channels.{$channel}.channels"), $channel);
        }

        // Retenciones: seguridad/pagos conservan más que integraciones.
        $this->assertSame(90, (int) config('logging.channels.security_file.days'));
        $this->assertSame(90, (int) config('logging.channels.payments_file.days'));
        $this->assertSame(14, (int) config('logging.channels.integrations_file.days'));

        // Todos los archivos de dominio llevan redacción.
        foreach (['security_file', 'payments_file', 'workers_file', 'integrations_file', 'single', 'daily', 'structured'] as $file) {
            $this->assertContains(RedactSecrets::class, (array) config("logging.channels.{$file}.tap"), $file);
        }
    }

    private function writeRedactedRecord(array $context): string
    {
        $suffix = str_replace('.', '', uniqid('', true));
        $channel = "test_throwable_redact_{$suffix}";
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR."charbook-{$suffix}.log";
        config([
            "logging.channels.{$channel}" => [
                'driver' => 'single',
                'path' => $path,
                'level' => 'debug',
                'tap' => [RedactSecrets::class],
            ],
        ]);

        try {
            Log::channel($channel)->error('Registro controlado', $context);

            return (string) file_get_contents($path);
        } finally {
            Log::forgetChannel($channel);
            @unlink($path);
        }
    }
}

final class LoggingCustomException extends \RuntimeException
{
    public function __construct(
        string $message,
        int $code,
        ?\Throwable $previous,
        public array $diagnostics,
    ) {
        parent::__construct($message, $code, $previous);
    }
}

final class LoggingJsonContext implements \JsonSerializable
{
    public static int $jsonSerializeCalls = 0;

    public ?self $self = null;

    public function __construct(
        public mixed $failure,
        public array $metadata,
    ) {}

    public function jsonSerialize(): mixed
    {
        self::$jsonSerializeCalls++;

        throw new \LogicException('jsonSerialize no debe ejecutarse');
    }
}
