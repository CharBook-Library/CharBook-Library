<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Autoridad CANÓNICA de ordenamiento de eventos de suscripción de Stripe.
 *
 * Existe por stripe_subscription_id y NO depende de que exista una fila
 * `subscriptions` local: así una cancelación que llega antes que el checkout deja
 * rastro persistente y bloquea a un evento posterior más antiguo.
 *
 * Las columnas `stripe_last_event_*` de `subscriptions` se mantienen sincronizadas
 * por compatibilidad y diagnóstico, pero la decisión SIEMPRE se toma sobre este
 * marcador, bloqueado con lockForUpdate dentro de la transacción.
 */
class StripeSubscriptionEventMarker extends Model
{
    /** Mass assignment restringido: solo metadatos de ordenamiento. */
    protected $fillable = [
        'stripe_subscription_id',
        'last_event_created',
        'last_event_priority',
        'last_event_id',
        'last_event_type',
        'last_current_period_end',
    ];

    protected $casts = [
        'last_event_created' => 'integer',
        'last_event_priority' => 'integer',
        'last_current_period_end' => 'integer',
    ];
}
