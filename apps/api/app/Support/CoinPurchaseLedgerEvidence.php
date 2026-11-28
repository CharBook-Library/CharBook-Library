<?php

namespace App\Support;

use App\Models\StripeCoinPurchase;
use Illuminate\Support\Carbon;

/**
 * Evaluador READ-ONLY de la evidencia financiera de una compra de CharCoins.
 *
 * Es la ÚNICA definición de «esta compra ya fue acreditada». La usan a la vez el
 * backfill (`2026_08_03_140000`) y la auditoría read-only, de modo que no puedan
 * divergir: si la auditoría recalculara la evidencia con otra regla, un backfill
 * incorrecto pasaría desapercibido.
 *
 * No consulta la base de datos: recibe la evidencia ya recogida en lote (para evitar
 * N+1) y se limita a decidir. No muta nada.
 *
 * REGLA — solo hay acreditación demostrada cuando TODO coincide sin ambigüedad:
 *
 *   CoinTransaction  exactamente una, con `idempotency_key = stripe:{session}` EXACTA,
 *                    del mismo comprador, `type = purchase`, moneda `premium` y
 *                    `amount` idéntico a `total_coins`.
 *   RevenueEvent     exactamente uno, `category = coin_purchase`,
 *                    `stripe_object_id = {session}`, mismo comprador e importe
 *                    coherente con `original_amount_cents`.
 *   Compra           en un estado que implica acreditación, con snapshot íntegro
 *                    (`total_coins = base + bonus`, importe positivo, moneda USD).
 *
 * Coincidencia parcial, duplicados, otro usuario, otras monedas u otro importe NO son
 * evidencia: son `evidence_conflict`, que queda fail-closed ante cualquier redelivery.
 */
final class CoinPurchaseLedgerEvidence
{
    /** Evidencia completa y unívoca: la compra ya se acreditó. */
    public const VERDICT_LEDGER = StripeCoinPurchase::BACKFILL_LEDGER;

    /** Evidencia ausente, parcial, duplicada o contradictoria: fail-closed. */
    public const VERDICT_CONFLICT = StripeCoinPurchase::BACKFILL_CONFLICT;

    /** Estados que nunca acreditaron: no requieren backfill. */
    public const VERDICT_UNTOUCHED = 'untouched';

    /** Moneda del monedero en la que se acreditan las CharCoins. */
    public const WALLET_CURRENCY = 'premium';

    /** Tipo de movimiento con el que se acredita una compra. */
    public const WALLET_TYPE = 'purchase';

    /**
     * Formatos de marca temporal admitidos, en orden. Cubren lo que devuelven
     * PostgreSQL y SQLite y lo que produce una serialización ISO-8601.
     *
     * @var list<string>
     */
    private const ACCEPTED_TIMESTAMP_FORMATS = [
        'Y-m-d H:i:s',      // PostgreSQL / SQLite
        'Y-m-d H:i:s.u',    // con fracción de segundo
        'Y-m-d\TH:i:sP',    // ISO-8601 con offset (+00:00)
        'Y-m-d\TH:i:s.uP',  // ISO-8601 con fracción y offset
        'Y-m-d\TH:i:s\Z',   // ISO-8601 en Zulu
    ];

    /** Rango de años con evidencia utilizable; fuera de él no se confirma nada. */
    private const MIN_YEAR = 2000;

    private const MAX_YEAR = 2200;

    /**
     * @param  object  $purchase  fila de `stripe_coin_purchases`
     * @param  list<object>  $coinTransactions  candidatas por `idempotency_key` exacta
     * @param  list<object>  $revenueEvents  candidatos por `stripe_object_id` y categoría
     * @return array{verdict:string,reasons:list<string>,fulfilled_at:?string}
     */
    public static function evaluate(object $purchase, array $coinTransactions, array $revenueEvents): array
    {
        $status = (string) ($purchase->status ?? '');

        // Los estados que jamás acreditaron no necesitan backfill y no se tocan.
        if (! in_array($status, StripeCoinPurchase::FULFILLED_STATUSES, true)) {
            return self::verdict(self::VERDICT_UNTOUCHED, [], null);
        }

        $reasons = [];
        $session = (string) ($purchase->stripe_checkout_session_id ?? '');
        $userId = (int) ($purchase->user_id ?? 0);
        $totalCoins = (int) ($purchase->total_coins ?? 0);
        $baseCoins = (int) ($purchase->base_coins ?? 0);
        $bonusCoins = (int) ($purchase->bonus_coins ?? 0);
        $amountCents = (int) ($purchase->original_amount_cents ?? 0);
        $currency = strtolower((string) ($purchase->currency ?? ''));

        // ── Snapshot íntegro ───────────────────────────────────────────────────────
        if ($session === '') {
            $reasons[] = 'sin_session';
        }
        if ($userId <= 0) {
            $reasons[] = 'sin_usuario';
        }
        if ($amountCents <= 0) {
            $reasons[] = 'importe_no_positivo';
        }
        if ($totalCoins <= 0 || $totalCoins !== $baseCoins + $bonusCoins) {
            $reasons[] = 'snapshot_de_monedas_incoherente';
        }
        if ($currency !== StripeCoinPurchase::CURRENCY) {
            $reasons[] = 'moneda_no_admitida';
        }

        // ── CoinTransaction: exactamente una y equivalente ─────────────────────────
        $expectedKey = "stripe:{$session}";
        // La clave debe ser EXACTA: `stripe:cs_abc` y `stripe:cs_abcd` son distintas.
        $coins = array_values(array_filter(
            $coinTransactions,
            fn ($t) => (string) ($t->idempotency_key ?? '') === $expectedKey,
        ));

        if (count($coins) === 0) {
            $reasons[] = 'coin_transaction_ausente';
        } elseif (count($coins) > 1) {
            $reasons[] = 'coin_transaction_duplicada';
        } else {
            $tx = $coins[0];
            if ((int) ($tx->user_id ?? 0) !== $userId) {
                $reasons[] = 'coin_transaction_de_otro_usuario';
            }
            if ((string) ($tx->type ?? '') !== self::WALLET_TYPE) {
                $reasons[] = 'coin_transaction_de_otro_tipo';
            }
            if (strtolower((string) ($tx->currency ?? '')) !== self::WALLET_CURRENCY) {
                $reasons[] = 'coin_transaction_en_otra_moneda';
            }
            if ((int) ($tx->amount ?? 0) !== $totalCoins) {
                $reasons[] = 'coin_transaction_con_monedas_distintas';
            }
        }

        // ── RevenueEvent: exactamente uno, positivo y coherente ────────────────────
        $revenues = array_values(array_filter(
            $revenueEvents,
            fn ($e) => (string) ($e->stripe_object_id ?? '') === $session
                && (string) ($e->category ?? '') === 'coin_purchase',
        ));

        if (count($revenues) === 0) {
            $reasons[] = 'revenue_event_ausente';
        } elseif (count($revenues) > 1) {
            $reasons[] = 'revenue_event_duplicado';
        } else {
            $revenue = $revenues[0];
            if ((int) ($revenue->user_id ?? 0) !== $userId) {
                $reasons[] = 'revenue_event_de_otro_usuario';
            }
            // Comparación en CENTAVOS ENTEROS, no por tolerancia de coma flotante:
            // `gross_usd` se convierte exactamente y debe coincidir dígito a dígito.
            $grossCents = self::usdToCents($revenue->gross_usd ?? null);
            if ($grossCents === null) {
                $reasons[] = 'revenue_event_con_importe_no_interpretable';
            } elseif ($grossCents <= 0) {
                $reasons[] = 'revenue_event_no_positivo';
            } elseif ($grossCents !== $amountCents) {
                $reasons[] = 'revenue_event_con_importe_distinto';
            }
        }

        // ── Fecha autoritativa: debe existir y ser interpretable ───────────────────
        $fulfilledAt = null;
        if (! $reasons) {
            $fulfilledAt = self::normalisedTimestamp($coins[0]->created_at ?? null);
            if ($fulfilledAt === null) {
                $reasons[] = 'coin_transaction_con_fecha_invalida';
            }
        }

        if ($reasons) {
            return self::verdict(self::VERDICT_CONFLICT, $reasons, null);
        }

        // FECHA AUTORITATIVA: `created_at` de la CoinTransacción. Es el registro
        // durable del crédito en el monedero, que es exactamente lo que significa
        // «cumplida». El RevenueEvent se escribió en la MISMA transacción de base de
        // datos, así que cualquier diferencia entre ambos es de subsegundo; se elige la
        // del monedero por ser el efecto que ve el comprador. Nunca se usa el
        // `created_at` de la compra: esa fila existe desde antes de cobrar.
        return self::verdict(self::VERDICT_LEDGER, [], $fulfilledAt);
    }

    /**
     * Normaliza la fecha de la evidencia a `Y-m-d H:i:s`, formato que entienden tanto
     * PostgreSQL como SQLite. Devuelve null si falta o no es interpretable: sin fecha
     * válida NO hay `ledger_confirmed`, porque `fulfilled_at` quedaría inventado.
     *
     * No se usa `created_at` de la compra como respaldo: esa fila existe desde antes
     * de cobrar y no demuestra nada.
     */
    private static function normalisedTimestamp(mixed $value): ?string
    {
        // Un DateTimeInterface ya es una fecha real: solo falta normalizar la zona y
        // comprobar el rango, EXACTAMENTE igual que para los strings.
        if ($value instanceof \DateTimeInterface) {
            return self::inUtcWithinRange(\DateTimeImmutable::createFromInterface($value));
        }

        if (! is_string($value)) {
            return null; // null, números, arrays, objetos, recursos…
        }

        $text = trim($value);
        if ($text === '') {
            return null;
        }

        // Validación ESTRICTA con round-trip. `Carbon::parse()` no sirve como validador
        // porque «repara» fechas imposibles en silencio: `2026-02-30` se convertía en
        // `2026-03-02` y se daba por evidencia buena. Aquí, para cada formato admitido:
        //   1. se exige que `createFromFormat` no emita errores NI warnings
        //      («The parsed date was invalid» viaja como warning);
        //   2. se reconstruye el texto con el mismo formato y debe coincidir carácter a
        //      carácter con la entrada.
        // Un mes 13, un día 00, una hora 25 o un 30 de febrero fallan una u otra.
        foreach (self::ACCEPTED_TIMESTAMP_FORMATS as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $text, new \DateTimeZone('UTC'));
            $problems = \DateTimeImmutable::getLastErrors();

            if ($parsed === false) {
                continue;
            }
            if (is_array($problems) && (($problems['error_count'] ?? 0) > 0 || ($problems['warning_count'] ?? 0) > 0)) {
                continue; // el parser tuvo que «arreglar» algo: no es una fecha válida
            }
            if ($parsed->format($format) !== $text) {
                continue; // round-trip fallido
            }

            return self::inUtcWithinRange($parsed);
        }

        return null;
    }

    /**
     * ZONA HORARIA — política explícita: el offset NO se descarta, se APLICA. La fecha
     * se convierte a UTC y se devuelve como `Y-m-d H:i:s`, formato que entienden tanto
     * PostgreSQL como SQLite. Un `2026-08-01T09:30:00-06:00` devuelve, por tanto,
     * `2026-08-01 15:30:00`. Un texto sin offset se interpreta como UTC.
     *
     * El rango de años (2000–2200) se aplica DESPUÉS de convertir, e igual para strings
     * y para DateTimeInterface: fuera de él no hay evidencia utilizable.
     */
    private static function inUtcWithinRange(\DateTimeImmutable $moment): ?string
    {
        $utc = $moment->setTimezone(new \DateTimeZone('UTC'));
        $year = (int) $utc->format('Y');

        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
            return null;
        }

        return $utc->format('Y-m-d H:i:s');
    }

    /**
     * Convierte un importe en USD a CENTAVOS ENTEROS, exactamente.
     *
     * Sustituye a la comparación por tolerancia (`abs(...) < 0.005`), que aceptaba
     * medio centavo de diferencia. Aquí se exige coincidencia dígito a dígito:
     *
     *  - se admiten enteros, floats sin parte fraccionaria conflictiva y strings
     *    decimales con COMO MUCHO dos decimales;
     *  - más de dos decimales es ambiguo y se RECHAZA en vez de redondearse;
     *  - no hay conversión de divisa: la política vigente es solo USD y la comprueba
     *    aparte `assertSupportedCurrency`.
     */
    public static function usdToCents(mixed $value): ?int
    {
        // FUNCIÓN TOTAL: cualquier entrada devuelve un int válido o null. Nunca lanza
        // TypeError, ValueError ni warning, y nunca desborda.
        if ($value === null || is_bool($value) || is_array($value) || is_object($value) || is_resource($value)) {
            return null;
        }

        if (is_int($value)) {
            // Se pasa por la MISMA ruta de strings: así el límite se comprueba con
            // aritmética de texto y nunca se multiplica un entero que pueda desbordar.
            $sign = $value < 0 ? '-' : '';

            return self::centsFromDecimalParts($sign, ltrim((string) $value, '-'), '00');
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null; // INF, -INF, NAN
            }

            // POLÍTICA DE FLOATS — determinista e independiente de la configuración.
            // La fuente productiva es `revenue_events.gross_usd`, una columna DECIMAL
            // que PDO entrega como STRING; un float solo aparece en pruebas o en código
            // que ya perdió precisión.
            //
            // No se usa `var_export()` porque su salida depende de `serialize_precision`
            // (con 53, `1.99` se imprime como `1.9899999999999999` y se rechazaría).
            // En su lugar se hace un ROUND-TRIP EXACTO: `sprintf('%.2F')` —precisión
            // fija en el propio formato e independiente del locale y de todo ajuste
            // global— propone un candidato de dos decimales, y ese candidato se acepta
            // SOLO si al volver a float es IDÉNTICO al original. La comparación es de
            // identidad exacta, no una tolerancia: el redondeo genera el candidato,
            // nunca decide la aceptación.
            //
            //   1.99        → "1.99"   → (float) "1.99" === 1.99        → 199
            //   1.00000001  → "1.00"   → 1.0 !== 1.00000001             → null
            //   1.99000001  → "1.99"   → 1.99 !== 1.99000001            → null
            //   1.005       → "1.01"   → 1.01 !== 1.005                 → null
            $candidate = sprintf('%.2F', $value);

            return (float) $candidate === $value ? self::usdToCents($candidate) : null;
        }

        if (! is_string($value)) {
            return null;
        }

        // Ni espacios, ni coma decimal, ni notación científica, ni más de dos decimales.
        // Se valida el texto TAL CUAL: no se recorta ni se normaliza antes. La parte
        // entera NO se limita en longitud aquí — el desbordamiento se decide después,
        // comparando strings, para poder rechazar miles de dígitos sin convertir nada.
        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $value, $m) !== 1) {
            return null;
        }

        return self::centsFromDecimalParts($m[1], $m[2], str_pad($m[3] ?? '', 2, '0'));
    }

    /**
     * Compone los centavos a partir de las partes DECIMALES COMO TEXTO, sin pasar en
     * ningún momento por float ni por un entero que pueda desbordar.
     *
     * Concatenar dólares y los dos dígitos de fracción equivale a `dólares × 100 +
     * centavos`, así que el importe completo en centavos se construye como string y se
     * compara con `(string) PHP_INT_MAX` primero por LONGITUD y después con `strcmp`.
     * El cast a int ocurre ÚNICAMENTE después de demostrar que cabe.
     *
     * `"92233720368547758.07"` da exactamente `PHP_INT_MAX`; `"…​.08"` ya no cabe y
     * devuelve null, igual que un literal de miles de dígitos.
     *
     * @param  string  $sign  '' o '-'
     * @param  string  $dollars  parte entera, solo dígitos
     * @param  string  $fraction  exactamente dos dígitos
     */
    private static function centsFromDecimalParts(string $sign, string $dollars, string $fraction): ?int
    {
        // Ceros iniciales eliminados de forma controlada: "01.00" → "1", "000" → "0".
        $digits = ltrim($dollars.$fraction, '0');
        if ($digits === '') {
            return 0; // "0", "0.00", "-0.00"
        }

        $limit = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($limit)
            || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            return null; // no cabe en un int: se rechaza sin convertir
        }

        $cents = (int) $digits;

        return $sign === '-' ? -$cents : $cents;
    }

    /**
     * @param  list<string>  $reasons
     * @return array{verdict:string,reasons:list<string>,fulfilled_at:?string}
     */
    private static function verdict(string $verdict, array $reasons, ?string $fulfilledAt): array
    {
        return ['verdict' => $verdict, 'reasons' => $reasons, 'fulfilled_at' => $fulfilledAt];
    }
}
