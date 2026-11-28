<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ciclo de vida del cumplimiento (fulfillment) de una compra de CharCoins.
 *
 * Hasta ahora la compra se registraba en `checkout.session.completed` y las monedas se
 * acreditaban SIEMPRE, sin mirar `payment_status`. Con métodos de pago de notificación
 * diferida (SEPA, boleto, OXXO, ACH…) esa sesión llega con `payment_status = unpaid`:
 * se estaban acreditando monedas ANTES de cobrar.
 *
 * MÁQUINA DE ESTADOS (ver StripeCoinPurchase::STATUS_TRANSITIONS):
 *
 *   pending_payment ─┬─> payment_failed ─┬─> pending_charge ──> confirmed
 *                    │   (reintentable)  │
 *                    ├──────────────────>┤
 *                    └─> failed (terminal, la sesión murió)
 *
 *  - `fulfilled_at` es el TOKEN DURABLE de cumplimiento. La acreditación se reclama con
 *    un UPDATE condicional sobre esta columna DENTRO de la misma transacción que el
 *    RevenueEvent y el monedero, así que dos entregas del mismo checkout (event IDs
 *    distintos) no pueden crear dos RevenueEvent positivos, y un fallo posterior
 *    revierte también el reclamo. La idempotencia del monedero no bastaba.
 *  - `failed_at`/`failure_code` registran el último fallo de pago, sin acreditar nada.
 *
 * Migración ADITIVA y sin backfill: no toca las anteriores, ya aplicadas.
 *
 * FILAS EXISTENTES — las tres columnas son NULLABLE y SIN default, así que toda fila
 * previa queda con `fulfilled_at = NULL`, `failed_at = NULL`, `failure_code = NULL`.
 * Es deliberado: un default como `fulfilled_at = now()` daría por cumplida una compra
 * que nadie verificó. Con NULL, esas filas se comportan como «no cumplidas» y el
 * cumplimiento vuelve a exigir un `payment_status = paid` real. En este repositorio la
 * tabla se creó en el commit anterior y está VACÍA en PostgreSQL local (0 filas), así
 * que no hay ninguna fila afectada hoy.
 *
 * COMPATIBILIDAD — `timestamp nullable` y `varchar(60) nullable` existen en PostgreSQL
 * y en SQLite; los dos índices son simples. No hay CHECK ni FK que SQLite no admita.
 * `down()` revierte índices y columnas en orden inverso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_coin_purchases', function (Blueprint $table) {
            $table->timestamp('fulfilled_at')->nullable()->after('status');
            $table->timestamp('failed_at')->nullable()->after('fulfilled_at');
            $table->string('failure_code', 60)->nullable()->after('failed_at');

            $table->index('fulfilled_at');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('stripe_coin_purchases', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['fulfilled_at']);
            $table->dropColumn(['fulfilled_at', 'failed_at', 'failure_code']);
        });
    }
};
