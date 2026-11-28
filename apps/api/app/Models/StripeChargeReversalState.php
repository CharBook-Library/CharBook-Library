<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Estado agregado de reversiones de UN cargo de Stripe.
 *
 * Es el punto de serialización: toda reversión (refund o disputa) bloquea esta fila
 * con `lockForUpdate()` ANTES de calcular importes, de modo que dos objetos
 * distintos del mismo cargo no puedan comprometer más del 100 % en paralelo.
 *
 * Contabilidad SIEMPRE en centavos enteros:
 *   refundTarget = max(refund_objects_cents, refund_checkpoint_cents)
 *   remaining    = original_amount_cents − total_applied_cents
 *   0 <= total_applied_cents <= original_amount_cents
 */
class StripeChargeReversalState extends Model
{
    /**
     * Invariantes financieros. Se imponen como CHECK en PostgreSQL (la migración los
     * añade por driver) y la auditoría read-only los reevalúa en PHP donde el motor no
     * los soporta. `unsignedBigInteger` NO protege en PostgreSQL: es un bigint con
     * signo, así que sin estos CHECK un valor negativo entraría sin resistencia.
     *
     * @var array<string,string>
     */
    public const CHECK_CONSTRAINTS = [
        'stripe_charge_reversal_states_amount_positive' => 'original_amount_cents > 0',
        'stripe_charge_reversal_states_refund_objects_non_negative' => 'refund_objects_cents >= 0',
        'stripe_charge_reversal_states_refund_checkpoint_non_negative' => 'refund_checkpoint_cents >= 0',
        'stripe_charge_reversal_states_refund_applied_non_negative' => 'refund_applied_cents >= 0',
        'stripe_charge_reversal_states_dispute_applied_non_negative' => 'dispute_applied_cents >= 0',
        'stripe_charge_reversal_states_total_applied_non_negative' => 'total_applied_cents >= 0',
        'stripe_charge_reversal_states_applied_coins_non_negative' => 'applied_coins >= 0',
        'stripe_charge_reversal_states_total_is_sum_of_channels' => 'total_applied_cents = refund_applied_cents + dispute_applied_cents',
        'stripe_charge_reversal_states_total_within_original' => 'total_applied_cents <= original_amount_cents',
    ];

    protected $fillable = [
        'stripe_charge_id',
        'stripe_coin_purchase_id',
        'association_fingerprint',
        'user_id',
        'coin_package_id',
        'original_amount_cents',
        'refund_objects_cents',
        'refund_checkpoint_cents',
        'refund_applied_cents',
        'dispute_applied_cents',
        'total_applied_cents',
        'applied_coins',
        'status',
        'meta',
    ];

    protected $casts = [
        'stripe_coin_purchase_id' => 'integer',
        'original_amount_cents' => 'integer',
        'refund_objects_cents' => 'integer',
        'refund_checkpoint_cents' => 'integer',
        'refund_applied_cents' => 'integer',
        'dispute_applied_cents' => 'integer',
        'total_applied_cents' => 'integer',
        'applied_coins' => 'integer',
        'meta' => 'array',
    ];

    /** Centavos que aún pueden revertirse de este cargo. */
    public function remainingCents(): int
    {
        return max(0, $this->original_amount_cents - $this->total_applied_cents);
    }

    /** Objetivo del canal refund: el mayor entre objetos conocidos y checkpoint. */
    public function refundTargetCents(): int
    {
        return max($this->refund_objects_cents, $this->refund_checkpoint_cents);
    }
}
