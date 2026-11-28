<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Endurece la asociación de la compra inmutable. CORRECTIVA y ADITIVA: no edita las
 * migraciones ya aplicadas, las enmienda.
 *
 * 1) `user_id` pasa de CASCADE a RESTRICT. Una compra es un registro FINANCIERO: no
 *    puede evaporarse porque alguien borre físicamente al usuario. El modelo `User`
 *    no usa SoftDeletes, no existe columna `deleted_at` y ninguna ruta de la
 *    aplicación borra usuarios (el panel solo cambia estado de cuenta), así que un
 *    DELETE físico solo puede venir de una acción manual: que falle en voz alta.
 *
 * 2) `original_coin_package_id` — identificador histórico INMUTABLE del paquete, sin
 *    FK, para que borrar el catálogo no lo toque. `coin_package_id` se mantiene como
 *    referencia viva con `nullOnDelete`. Hasta ahora el paquete histórico solo vivía
 *    en `safe_meta`, que es una columna modificable: no podía ser la única fuente.
 *
 * El backfill copia `coin_package_id` dentro de la MISMA fila: es determinista y sin
 * ambigüedad (no es una reconciliación entre tablas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_coin_purchases', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::table('stripe_coin_purchases', function (Blueprint $table) {
            $table->unsignedBigInteger('original_coin_package_id')->nullable()->after('coin_package_id');
            $table->index('original_coin_package_id');
        });

        DB::table('stripe_coin_purchases')
            ->whereNull('original_coin_package_id')
            ->whereNotNull('coin_package_id')
            ->update(['original_coin_package_id' => DB::raw('coin_package_id')]);
    }

    public function down(): void
    {
        Schema::table('stripe_coin_purchases', function (Blueprint $table) {
            $table->dropIndex(['original_coin_package_id']);
            $table->dropColumn('original_coin_package_id');
        });

        Schema::table('stripe_coin_purchases', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
