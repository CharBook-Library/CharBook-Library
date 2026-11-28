<?php

use App\Models\StripeChargeReversalState;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vincula el agregado de reversiones a la compra inmutable y añade los invariantes
 * financieros que faltaban.
 *
 * ADITIVA: no toca la migración ya commiteada de `stripe_charge_reversal_states`.
 * Sin backfill — las filas legacy quedan con `stripe_coin_purchase_id` nulo y el
 * servicio decide qué hacer con ellas (vincular si están vacías, exigir
 * reconciliación si ya movieron dinero).
 *
 * Los CHECK son exclusivos de PostgreSQL (SQLite no admite ALTER TABLE ADD
 * CONSTRAINT); en SQLite los mismos invariantes los reevalúa la auditoría read-only.
 * ATENCIÓN: si un despliegue tuviera filas que violan un invariante, esta migración
 * FALLA en voz alta. Es intencionado: fuerza reconciliar antes de seguir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_charge_reversal_states', function (Blueprint $table) {
            $table->foreignId('stripe_coin_purchase_id')
                ->nullable()
                ->after('stripe_charge_id')
                ->constrained('stripe_coin_purchases')
                ->nullOnDelete();
            // Huella de (compra, usuario, importe, moneda, monedas, paquete): todo
            // evento posterior del mismo charge debe reproducirla exactamente.
            $table->string('association_fingerprint', 64)->nullable()->after('stripe_coin_purchase_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach (StripeChargeReversalState::CHECK_CONSTRAINTS as $name => $expression) {
                DB::statement("alter table \"stripe_charge_reversal_states\" add constraint \"{$name}\" check ({$expression})");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach (array_keys(StripeChargeReversalState::CHECK_CONSTRAINTS) as $name) {
                DB::statement("alter table \"stripe_charge_reversal_states\" drop constraint if exists \"{$name}\"");
            }
        }

        Schema::table('stripe_charge_reversal_states', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stripe_coin_purchase_id');
            $table->dropColumn('association_fingerprint');
        });
    }
};
