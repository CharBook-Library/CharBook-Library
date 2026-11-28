<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marcador de ordenamiento POR SUSCRIPCIÓN DE STRIPE, independiente de que exista
 * (todavía) una fila `subscriptions` local.
 *
 * Sin él, un customer.subscription.deleted/updated que llega ANTES de que exista la
 * fila local no deja rastro: se responde 2xx y el estado se pierde, de modo que un
 * checkout posterior —con una instantánea antigua— puede crear la fila como activa y
 * revivir una suscripción ya cancelada. El marcador es la autoridad canónica de
 * ordenamiento y se consulta bajo lock antes de aplicar cualquier evento.
 *
 * Solo guarda metadatos de ordenamiento: ningún secreto, customer ID, email ni dato
 * de pago.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_subscription_event_markers', function (Blueprint $table) {
            $table->id();
            // Clave natural del ordenamiento; unique para que dos workers no creen
            // dos marcadores de la misma suscripción (recuperación vía 23505).
            $table->string('stripe_subscription_id', 120)->unique();
            $table->unsignedBigInteger('last_event_created')->nullable();
            $table->unsignedSmallInteger('last_event_priority')->nullable();
            $table->string('last_event_id', 120)->nullable();
            $table->string('last_event_type', 80)->nullable();
            // Periodo del último evento aplicado: participa en el desempate cuando
            // timestamp y prioridad coinciden (nunca para acortar).
            $table->unsignedBigInteger('last_current_period_end')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_subscription_event_markers');
    }
};
