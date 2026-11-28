<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Normalización FAIL-CLOSED de SANCTUM_EXPIRATION_MINUTES.
 *
 * El guard de Sanctum trata 0/null como "sin expiración global": eso reabriría
 * los tokens perpetuos. Por eso `config/sanctum.php` debe resolver SIEMPRE a un
 * entero 1..43200, cayendo a 43200 (30 días) ante cualquier valor mal
 * configurado (vacío, espacios, texto, 0, negativo, decimal, booleano, o por
 * encima del máximo).
 *
 * Los tests reevalúan el propio config/sanctum.php con la variable en cada
 * estado, así se valida el archivo real (compatible con config:cache).
 */
class SanctumExpirationConfigTest extends TestCase
{
    private const KEY = 'SANCTUM_EXPIRATION_MINUTES';

    private const DEFAULT = 43200;

    #[DataProvider('expirationCases')]
    public function test_expiration_is_normalized(bool|string|null $raw, int $expected): void
    {
        $original = array_key_exists(self::KEY, $_SERVER) ? $_SERVER[self::KEY] : null;
        $hadOriginal = array_key_exists(self::KEY, $_SERVER);

        $this->setEnvValue($raw);

        try {
            $config = require config_path('sanctum.php');
            $resolved = $config['expiration'] ?? null;

            $this->assertSame($expected, $resolved, 'Valor crudo: '.var_export($raw, true));

            // Invariantes fail-closed: nunca null/false/0.
            $this->assertNotNull($resolved);
            $this->assertNotFalse($resolved);
            $this->assertIsInt($resolved);
            $this->assertGreaterThanOrEqual(1, $resolved);
            $this->assertLessThanOrEqual(self::DEFAULT, $resolved);
        } finally {
            if ($hadOriginal) {
                $this->setEnvValue(is_bool($original) ? $original : (string) $original);
            } else {
                unset($_SERVER[self::KEY], $_ENV[self::KEY]);
                putenv(self::KEY);
            }
        }
    }

    /** @return array<string, array{0: bool|string|null, 1: int}> */
    public static function expirationCases(): array
    {
        return [
            // ausente → default (raw null = no definir la variable)
            'ausente' => [null, self::DEFAULT],
            // valores válidos
            'entero válido' => ['600', 600],
            'entero válido (string)' => ['1440', 1440],
            'con espacios alrededor' => ['  600  ', 600],
            'límite exacto 43200' => ['43200', self::DEFAULT],
            'mínimo 1' => ['1', 1],
            // valores mal configurados → default (fail-closed)
            'vacío' => ['', self::DEFAULT],
            'solo espacios' => ['   ', self::DEFAULT],
            'texto inválido' => ['abc', self::DEFAULT],
            'cero' => ['0', self::DEFAULT],
            'negativo' => ['-5', self::DEFAULT],
            'decimal' => ['12.5', self::DEFAULT],
            'booleano false' => [false, self::DEFAULT],
            'booleano true' => [true, self::DEFAULT],
            'superior al máximo' => ['99999', self::DEFAULT],
        ];
    }

    /** config:cache debe poder construir un valor escalar (sin closures). */
    public function test_config_expiration_is_a_cacheable_scalar(): void
    {
        $config = require config_path('sanctum.php');
        $value = $config['expiration'];

        $this->assertIsInt($value);
        // Serializable sin closures (equivalente a lo que hace config:cache).
        $this->assertSame($value, unserialize(serialize($value)));
    }

    private function setEnvValue(bool|string|null $raw): void
    {
        if ($raw === null) {
            unset($_SERVER[self::KEY], $_ENV[self::KEY]);
            putenv(self::KEY);

            return;
        }

        $value = is_bool($raw) ? ($raw ? '(true)' : '(false)') : $raw;
        // env() de Laravel mapea "(true)"/"(false)" a booleanos reales.
        $_SERVER[self::KEY] = $value;
        $_ENV[self::KEY] = $value;
        putenv(self::KEY.'='.$value);
    }
}
