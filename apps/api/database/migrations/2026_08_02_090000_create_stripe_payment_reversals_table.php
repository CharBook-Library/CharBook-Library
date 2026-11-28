<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ledger DURABLE de reversiones (refunds y disputas) por OBJETO FINANCIERO.
 *
 * Hasta ahora la idempotencia dependía solo de `revenue_events.stripe_event_id`,
 * que identifica la ENTREGA del webhook, no la reversión: dos entregas del mismo
 * refund con event IDs distintos revertían dos veces. Además `charge.amount_refunded`
 * es ACUMULATIVO y se trataba como incremento, de modo que varios refunds parciales
 * sobrerrevertían monedas y ganancias.
 *
 * Esta tabla registra cada reversión por (kind, stripe_object_id) —refund.id o
 * dispute.id— y acumula por cargo la fracción realmente aplicada, de modo que el
 * total interno revertido de una compra nunca supera el 100 %.
 *
 * Migración ADITIVA: no toca datos existentes ni hace backfill.
 * No guarda secretos, datos de tarjeta, payload completo de Stripe ni emails.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_payment_reversals', function (Blueprint $table) {
            $table->id();
            // 'refund' | 'dispute'
            $table->string('kind', 20);
            // Identidad FINANCIERA: refund.id o dispute.id (no el event.id).
            $table->string('stripe_object_id', 120);
            // Cargo original: clave de correlación entre refunds y disputas.
            $table->string('stripe_charge_id', 120)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('coin_package_id')->nullable()->constrained('coin_packages')->nullOnDelete();
            // Entrega del webhook que creó esta fila (solo trazabilidad).
            $table->string('stripe_event_id', 120)->nullable();
            // Importe REPORTADO por el proveedor vs. importe realmente APLICADO.
            $table->unsignedBigInteger('provider_amount_cents')->default(0);
            $table->unsignedBigInteger('original_amount_cents')->default(0);
            $table->unsignedBigInteger('applied_amount_cents')->default(0);
            // Fracción del cargo original efectivamente aplicada por ESTA reversión.
            $table->decimal('applied_fraction', 8, 6)->default(0);
            // Monedas realmente revertidas por ESTA operación (delta, no total).
            $table->bigInteger('applied_coins')->default(0);
            // applied | duplicate_object | already_fully_reversed | partially_applied
            $table->string('status', 40);
            $table->jsonb('meta')->nullable();
            $table->timestamps();

            // Identidad financiera única: el mismo refund/dispute solo se aplica una vez.
            $table->unique(['kind', 'stripe_object_id']);
            $table->index('stripe_charge_id');
            $table->index('coin_package_id');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_payment_reversals');
    }
};
