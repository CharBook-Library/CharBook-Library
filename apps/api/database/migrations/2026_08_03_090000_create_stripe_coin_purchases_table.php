<?php

use App\Models\StripeCoinPurchase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot inmutable de cada compra de CharCoins.
 *
 * Hasta ahora el sistema no persistía NI el charge NI el payment intent: la única
 * huella local de una compra era `revenue_events.stripe_object_id` con el id de la
 * Checkout Session, y las monedas se recalculaban desde `coin_packages`, un catálogo
 * editable. Un reembolso, por tanto, no podía demostrar de quién era el cargo ni
 * cuántas monedas se habían acreditado realmente.
 *
 * Migración ADITIVA y sin backfill: las compras anteriores no tienen fila y quedan
 * deliberadamente en fail-closed (reconciliation_required) hasta reconciliarse a mano.
 *
 * `stripe_charge_id` es NULLABLE porque `checkout.session.completed` no trae el
 * charge: la compra nace correlacionada por PaymentIntent y el charge se completa
 * después, de forma idempotente, desde un evento autoritativo. El UNIQUE admite
 * varios NULL en PostgreSQL y SQLite, pero jamás dos compras para el mismo charge.
 *
 * No guarda datos sensibles: ni tarjetas, ni emails, ni tokens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_coin_purchases', function (Blueprint $table) {
            $table->id();
            $table->string('stripe_charge_id', 120)->nullable()->unique();
            $table->string('stripe_payment_intent_id', 120)->nullable()->unique();
            $table->string('stripe_checkout_session_id', 120)->nullable()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // El paquete es solo REFERENCIA HISTÓRICA: puede editarse o borrarse sin
            // que eso altere nunca las monedas que hay que revertir.
            $table->foreignId('coin_package_id')->nullable()->constrained('coin_packages')->nullOnDelete();
            $table->unsignedBigInteger('original_amount_cents');
            $table->string('currency', 10)->default('usd');
            // Monedas REALMENTE acreditadas, desglosadas.
            $table->unsignedBigInteger('base_coins');
            $table->unsignedBigInteger('bonus_coins')->default(0);
            $table->unsignedBigInteger('total_coins');
            $table->string('status', 30)->default(StripeCoinPurchase::STATUS_PENDING_CHARGE);
            $table->jsonb('safe_meta')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('coin_package_id');
        });

        // `unsignedBigInteger` NO protege en PostgreSQL (es un bigint con signo), así
        // que los invariantes se imponen con CHECK explícitos y nombrados. SQLite no
        // admite ALTER TABLE ADD CONSTRAINT: allí los verifica la auditoría en PHP.
        if (DB::getDriverName() === 'pgsql') {
            foreach (StripeCoinPurchase::CHECK_CONSTRAINTS as $name => $expression) {
                DB::statement("alter table \"stripe_coin_purchases\" add constraint \"{$name}\" check ({$expression})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_coin_purchases');
    }
};
