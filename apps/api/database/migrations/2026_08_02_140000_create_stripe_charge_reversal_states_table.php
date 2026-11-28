<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estado AGREGADO por cargo: la fila que serializa todas las reversiones.
 *
 * `StripePaymentReversal::where('stripe_charge_id', …)->lockForUpdate()` NO protege
 * nada cuando aún no hay filas: dos reversiones distintas del mismo cargo (por
 * ejemplo un refund y una disputa) podían leer ambas "0 aplicado" y comprometer más
 * del 100 %. Esta fila existe SIEMPRE antes de calcular, y su `SELECT … FOR UPDATE`
 * es la exclusión mutua real por cargo.
 *
 * Toda la contabilidad vive en CENTAVOS ENTEROS. `applied_fraction` de
 * stripe_payment_reversals queda como dato derivado de presentación/auditoría.
 *
 * Migración ADITIVA, sin backfill. No guarda secretos ni datos personales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_charge_reversal_states', function (Blueprint $table) {
            $table->id();
            // Exclusión mutua: una sola fila por cargo.
            $table->string('stripe_charge_id', 120)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('coin_package_id')->nullable()->constrained('coin_packages')->nullOnDelete();
            // Importe del cargo original. Si es <= 0 no se puede revertir nada.
            $table->unsignedBigInteger('original_amount_cents')->default(0);
            // Canal REFUND: suma de refund objects conocidos y máximo checkpoint
            // informado por charge.amount_refunded. El objetivo del canal es el MAYOR
            // de ambos, lo que resuelve los dos órdenes de llegada sin duplicar.
            $table->unsignedBigInteger('refund_objects_cents')->default(0);
            $table->unsignedBigInteger('refund_checkpoint_cents')->default(0);
            $table->unsignedBigInteger('refund_applied_cents')->default(0);
            // Canal DISPUTE: incremental, cada dispute.id aporta su importe.
            $table->unsignedBigInteger('dispute_applied_cents')->default(0);
            // Total aplicado (refund + dispute), nunca mayor que original_amount_cents.
            $table->unsignedBigInteger('total_applied_cents')->default(0);
            $table->unsignedBigInteger('applied_coins')->default(0);
            $table->string('status', 40)->default('open');
            $table->jsonb('meta')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_charge_reversal_states');
    }
};
