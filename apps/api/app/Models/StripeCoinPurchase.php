<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SNAPSHOT INMUTABLE de una compra de CharCoins.
 *
 * Antes de esta tabla no existía ninguna fila local capaz de afirmar que un charge
 * de Stripe pertenecía a un usuario, cuántas monedas acreditó ni cuánto costó: el
 * `charge_id` no se guardaba en ningún sitio y las monedas se recalculaban desde
 * `coin_packages`, que es un catálogo EDITABLE. Reembolsar leyendo el catálogo
 * devolvía lo que el paquete vale HOY, no lo que el comprador recibió.
 *
 * Esta fila registra lo REALMENTE acreditado y no se modifica después de
 * confirmarse; lo único que puede completarse más tarde es `stripe_charge_id`,
 * cuando un evento autoritativo revela el charge del PaymentIntent.
 */
class StripeCoinPurchase extends Model
{
    /** Sesión creada y snapshot congelado; el pago AÚN no está confirmado. */
    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    /**
     * Un intento de pago falló pero la operación SIGUE VIVA: Stripe admite reintento
     * sobre el mismo PaymentIntent. No es terminal y puede llegar a `paid`.
     */
    public const STATUS_PAYMENT_FAILED = 'payment_failed';

    /** Pago confirmado y monedas acreditadas; falta conocer el charge. */
    public const STATUS_PENDING_CHARGE = 'pending_charge';

    /** Pago confirmado y charge conocido. */
    public const STATUS_CONFIRMED = 'confirmed';

    /**
     * La SESIÓN de checkout quedó definitivamente fallida
     * (`checkout.session.async_payment_failed`). Terminal: no puede cumplirse.
     */
    public const STATUS_FAILED = 'failed';

    /**
     * Moneda ÚNICA admitida. El checkout se crea en USD y la contabilidad vive en
     * `gross_usd`/`platform_usd`: aceptar otra moneda escribiría importes en una
     * divisa distinta bajo un nombre que dice dólares. No hay conversión FX.
     */
    public const CURRENCY = 'usd';

    /**
     * MÁQUINA DE ESTADOS. `estado actual => estados a los que puede pasar`.
     *
     *  pending_payment  — sin efectos financieros. Reintentable. Puede llegar a paid.
     *  payment_failed   — sin efectos financieros. REINTENTABLE: Stripe admite otro
     *                     intento sobre el mismo PaymentIntent, así que sí puede
     *                     llegar a paid. No es terminal.
     *  pending_charge   — CUMPLIDA (monedas acreditadas), falta el charge.
     *  confirmed        — CUMPLIDA y con charge. Terminal por esta vía; revertir es
     *                     competencia de refund/dispute.
     *  failed           — TERMINAL. La sesión murió; no puede cumplirse sin una
     *                     reconciliación manual explícita.
     *
     * @var array<string,list<string>>
     */
    public const STATUS_TRANSITIONS = [
        self::STATUS_PENDING_PAYMENT => [
            self::STATUS_PAYMENT_FAILED,
            self::STATUS_PENDING_CHARGE,
            self::STATUS_CONFIRMED,
            self::STATUS_FAILED,
        ],
        self::STATUS_PAYMENT_FAILED => [
            self::STATUS_PAYMENT_FAILED,
            self::STATUS_PENDING_CHARGE,
            self::STATUS_CONFIRMED,
            self::STATUS_FAILED,
        ],
        self::STATUS_PENDING_CHARGE => [self::STATUS_CONFIRMED],
        self::STATUS_CONFIRMED => [],
        self::STATUS_FAILED => [],
    ];

    /** Estados en los que las monedas YA están acreditadas. */
    public const FULFILLED_STATUSES = [self::STATUS_PENDING_CHARGE, self::STATUS_CONFIRMED];

    /**
     * Veredicto del backfill sobre filas ANTERIORES a `fulfilled_at`.
     *
     *  - `ledger_confirmed`: se demostró con ledger y monedero que ya se acreditó, y
     *    `fulfilled_at` se copió de esa evidencia (nunca se inventa).
     *  - `evidence_conflict`: la fila dice acreditada pero la evidencia falta o se
     *    contradice. FAIL-CLOSED: no puede cumplirse automáticamente.
     */
    public const BACKFILL_LEDGER = 'ledger_confirmed';

    public const BACKFILL_CONFLICT = 'evidence_conflict';

    /**
     * Campos financieros AUTORITATIVOS: inmutables DESDE LA CREACIÓN, no solo tras el
     * cumplimiento. Una compra en `pending_payment` ya representa un precio cotizado
     * al comprador; cambiarlo después sería cambiar lo que se le prometió.
     *
     * @var list<string>
     */
    public const IMMUTABLE_FIELDS = [
        'user_id',
        'original_coin_package_id',
        'original_amount_cents',
        'currency',
        'base_coins',
        'bonus_coins',
        'total_coins',
        'stripe_checkout_session_id',
    ];

    /**
     * Referencias que solo pueden evolucionar de NULL a un valor autoritativo y
     * después quedan fijadas.
     *
     * @var list<string>
     */
    public const WRITE_ONCE_FIELDS = ['stripe_payment_intent_id', 'stripe_charge_id'];

    /**
     * Invariantes financieros. Se aplican como CHECK en PostgreSQL (la migración los
     * añade por driver) y los reutiliza la auditoría read-only para evaluarlos en PHP
     * allí donde el motor no los soporta.
     *
     * @var array<string,string>
     */
    public const CHECK_CONSTRAINTS = [
        'stripe_coin_purchases_amount_positive' => 'original_amount_cents > 0',
        'stripe_coin_purchases_base_coins_non_negative' => 'base_coins >= 0',
        'stripe_coin_purchases_bonus_coins_non_negative' => 'bonus_coins >= 0',
        'stripe_coin_purchases_total_coins_positive' => 'total_coins > 0',
        'stripe_coin_purchases_total_coins_sum' => 'total_coins = base_coins + bonus_coins',
    ];

    protected $fillable = [
        'stripe_charge_id',
        'stripe_payment_intent_id',
        'stripe_checkout_session_id',
        'user_id',
        'coin_package_id',
        'original_coin_package_id',
        'original_amount_cents',
        'currency',
        'base_coins',
        'bonus_coins',
        'total_coins',
        'status',
        'fulfilled_at',
        'failed_at',
        'failure_code',
        'safe_meta',
    ];

    /**
     * `fulfilment_backfill` NO es fillable: es un veredicto financiero que solo escribe
     * la migración de backfill (Query Builder, fuera de Eloquent). Dejarlo asignable en
     * masa permitiría que un `update()` cualquiera convirtiera un `evidence_conflict`
     * en `ledger_confirmed` y reabriera una compra a doble acreditación.
     *
     * @var list<string>
     */
    public const CONTROLLED_FIELDS = ['fulfilment_backfill'];

    protected $casts = [
        'user_id' => 'integer',
        'coin_package_id' => 'integer',
        'original_coin_package_id' => 'integer',
        'original_amount_cents' => 'integer',
        'base_coins' => 'integer',
        'bonus_coins' => 'integer',
        'total_coins' => 'integer',
        'fulfilled_at' => 'datetime',
        'failed_at' => 'datetime',
        'safe_meta' => 'array',
    ];

    /**
     * Blindaje de inmutabilidad, activo DESDE LA CREACIÓN.
     *
     *  - Los campos financieros no cambian nunca.
     *  - `stripe_payment_intent_id` y `stripe_charge_id` solo van de NULL a un valor.
     *  - `status` solo se mueve por transiciones declaradas en STATUS_TRANSITIONS.
     *  - `fulfilled_at` solo se fija una vez (o se limpia en un rollback de la misma
     *    transacción, que nunca llega a persistirse).
     *
     * `safe_meta` sí es modificable y por eso NUNCA sustituye a un campo autoritativo.
     */
    protected static function booted(): void
    {
        static::updating(function (self $purchase) {
            foreach (self::IMMUTABLE_FIELDS as $field) {
                if ($purchase->isDirty($field)) {
                    throw new \RuntimeException(
                        "La compra {$purchase->id}: {$field} es inmutable desde la creación."
                    );
                }
            }

            foreach (self::WRITE_ONCE_FIELDS as $field) {
                if ($purchase->isDirty($field) && $purchase->getOriginal($field) !== null) {
                    throw new \RuntimeException(
                        "La compra {$purchase->id}: {$field} ya está fijado y no puede reasignarse."
                    );
                }
            }

            if ($purchase->isDirty('status')) {
                $from = (string) $purchase->getOriginal('status');
                $to = (string) $purchase->status;
                $allowed = self::STATUS_TRANSITIONS[$from] ?? [];

                if (! in_array($to, $allowed, true)) {
                    throw new \RuntimeException(
                        "La compra {$purchase->id}: transición de estado no permitida {$from} → {$to}."
                    );
                }
            }

            // `fulfilment_backfill` solo lo escribe el backfill por Query Builder.
            foreach (self::CONTROLLED_FIELDS as $field) {
                if ($purchase->isDirty($field)) {
                    throw new \RuntimeException(
                        "La compra {$purchase->id}: {$field} no puede modificarse por Eloquent."
                    );
                }
            }

            // `fulfilled_at` es de un solo sentido: una vez fijado no vuelve a null ni
            // cambia de fecha. Limpiarlo reabriría una compra ya acreditada.
            if ($purchase->isDirty('fulfilled_at') && $purchase->getOriginal('fulfilled_at') !== null) {
                throw new \RuntimeException("La compra {$purchase->id} ya fue cumplida.");
            }
        });
    }

    /** ¿El pago está confirmado y las monedas acreditadas? */
    public function isFulfilled(): bool
    {
        return $this->fulfilled_at !== null;
    }

    /** ¿Puede este estado llegar todavía a un pago confirmado? */
    public function isRetryable(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING_PAYMENT, self::STATUS_PAYMENT_FAILED], true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Huella de asociación del cargo. Todo evento posterior del mismo charge debe
     * reproducirla exactamente; si no, se trata como association_mismatch en vez de
     * conservar en silencio los valores del primer evento.
     */
    public function associationFingerprint(): string
    {
        return static::fingerprintFor(
            $this->id,
            (int) $this->user_id,
            (int) $this->original_amount_cents,
            (string) $this->currency,
            (int) $this->total_coins,
            $this->historicalPackageId(),
        );
    }

    /**
     * La huella usa `original_coin_package_id`, que es INMUTABLE y sin FK, nunca
     * `coin_package_id`: esa columna es `nullOnDelete` y borrar el catálogo
     * invalidaría la asociación, bloqueando reembolsos legítimos.
     */
    public static function fingerprintFor(
        ?int $purchaseId,
        int $userId,
        int $originalAmountCents,
        string $currency,
        int $totalCoins,
        ?int $originalPackageId = null,
    ): string {
        return hash('sha256', implode('|', [
            'v2',
            $purchaseId ?? 0,
            $userId,
            $originalAmountCents,
            strtolower($currency),
            $totalCoins,
            $originalPackageId ?? 0,
        ]));
    }

    /**
     * Paquete con el que se compró, aunque después se haya editado o borrado.
     *
     * `original_coin_package_id` es la fuente autoritativa: columna propia, sin FK y
     * jamás reescrita. `coin_package_id` (FK viva) y `safe_meta` solo actúan como
     * respaldo para filas anteriores a esa columna; `safe_meta` es modificable, así
     * que nunca puede ser la única fuente.
     */
    public function historicalPackageId(): ?int
    {
        if ($this->original_coin_package_id !== null) {
            return (int) $this->original_coin_package_id;
        }
        if ($this->coin_package_id !== null) {
            return (int) $this->coin_package_id;
        }

        return isset($this->safe_meta['coin_package_id']) ? (int) $this->safe_meta['coin_package_id'] : null;
    }
}
