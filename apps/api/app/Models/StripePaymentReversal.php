<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Reversión durable de un pago (refund o dispute), identificada por su OBJETO
 * financiero de Stripe —refund.id / dispute.id—, no por la entrega del webhook.
 *
 * Acumula por `stripe_charge_id` la fracción realmente aplicada, de modo que un
 * refund parcial seguido de otro refund o de una disputa nunca revierta más del
 * 100 % de la compra original.
 */
class StripePaymentReversal extends Model
{
    public const KIND_REFUND = 'refund';

    public const KIND_DISPUTE = 'dispute';

    protected $fillable = [
        'kind',
        'stripe_object_id',
        'stripe_charge_id',
        'user_id',
        'coin_package_id',
        'stripe_event_id',
        'provider_amount_cents',
        'original_amount_cents',
        'applied_amount_cents',
        'applied_fraction',
        'applied_coins',
        'status',
        'meta',
    ];

    protected $casts = [
        'provider_amount_cents' => 'integer',
        'original_amount_cents' => 'integer',
        'applied_amount_cents' => 'integer',
        'applied_fraction' => 'float',
        'applied_coins' => 'integer',
        'meta' => 'array',
    ];
}
