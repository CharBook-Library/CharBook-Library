<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    protected $guarded = [];
    protected $casts = [
        'current_period_end' => 'datetime',
        'renewal_reminder_for' => 'datetime',
        'cancel_at_period_end' => 'boolean',
        'stripe_last_event_created' => 'integer',
        'stripe_last_event_priority' => 'integer',
    ];
    public function user() { return $this->belongsTo(User::class); }

    /**
     * Suscripciones que conceden acceso AHORA — DEFINICIÓN CANÓNICA ÚNICA.
     *
     * Fail-closed: plan reconocido (premium|premium_plus), status canónico active
     * (Stripe normaliza active/trialing → active), y periodo presente
     * (current_period_end NO nulo y estrictamente > ahora, UTC). Fecha NULL, ==now,
     * pasada, canceled, past_due o plan desconocido NO cuentan.
     *
     * Fuente compartida por la AUTORIZACIÓN (UnlockService::activePlan) y por las
     * ACCIONES de billing (StripeService::upgradeSubscriptionPlan): así la decisión
     * y la acción operan siempre sobre exactamente las mismas filas — un upgrade
     * jamás toca una suscripción vencida/NULL que la autorización ya ignora.
     */
    public function scopeCanonicalActive(Builder $query): Builder
    {
        return $query
            ->whereIn('plan', ['premium_plus', 'premium'])
            ->where('status', 'active')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '>', now());
    }
}
