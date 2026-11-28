<?php

use App\Models\StripeCoinPurchase;
use App\Support\CoinPurchaseLedgerEvidence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill DETERMINISTA de `fulfilled_at` para las compras anteriores a esa columna.
 *
 * PROBLEMA — la migración anterior añade `fulfilled_at` NULL a TODAS las filas. Eso no
 * distingue una compra histórica ya acreditada de una nueva pendiente de cumplimiento:
 * tras el despliegue, una reentrega de `checkout.session.completed` sobre una compra
 * antigua vería `fulfilled_at IS NULL`, reclamaría el cumplimiento y crearía un SEGUNDO
 * RevenueEvent positivo. El monedero no se duplicaría (su clave de idempotencia es
 * `stripe:{session}`), pero la contabilidad sí.
 *
 * EVIDENCIA — la decide `CoinPurchaseLedgerEvidence`, la MISMA clase que reevalúa la
 * auditoría read-only. No basta con que «exista una CoinTransaction y algún
 * RevenueEvent»: se exige exactamente UNA de cada, con clave de idempotencia EXACTA,
 * mismo comprador, mismo tipo y moneda de monedero, monedas idénticas a `total_coins` e
 * importe coherente con `original_amount_cents`. Coincidencia parcial, duplicados u otro
 * usuario NO son evidencia.
 *
 * VEREDICTOS:
 *  - `ledger_confirmed` → `fulfilled_at` = `created_at` de la CoinTransacción
 *    (evidencia real; nunca un valor inventado ni el `created_at` de la compra).
 *  - `evidence_conflict` → fail-closed: el servicio se niega a cumplir la fila y la
 *    auditoría la reporta.
 *  - `untouched` → estados que nunca acreditaron (`pending_payment`, `payment_failed`,
 *    `failed`): no se tocan y el flujo normal puede cumplirlos.
 *
 * RENDIMIENTO — se recorre en lotes ordenados por id (`chunkById`, 500 filas) y por cada
 * lote se hacen DOS consultas agregadas (`whereIn`) en vez de dos por compra. En
 * PostgreSQL el coste es O(n/500) lotes con índices sobre `coin_transactions.
 * idempotency_key` (unique ya existente) y `revenue_events.stripe_object_id`; este
 * último NO tiene índice propio, así que en tablas grandes conviene revisarlo en el
 * preflight. No se carga ninguna tabla completa en memoria.
 *
 * PREFLIGHT OBLIGATORIO antes de aplicar en un entorno con datos:
 *   1. `php artisan billing:audit-payment-reversals` y resolver los hallazgos.
 *   2. Copia de seguridad de `stripe_coin_purchases`, `coin_transactions` y
 *      `revenue_events`.
 *   3. `php artisan migrate --pretend` para revisar el DDL.
 *   4. Comprobar el plan de `revenue_events` por `stripe_object_id` y valorar un índice
 *      si la tabla es grande.
 *   5. Tras aplicar: volver a auditar y reconciliar TODA fila `evidence_conflict` antes
 *      de habilitar los webhooks nuevos en Stripe.
 *
 * ROLLBACK — deliberadamente NO REVERSIBLE cuando ya hay marcas financieras: ver
 * `down()`. Destruir esa evidencia reabriría compras ya cumplidas a una nueva
 * acreditación, y eso es peor que dejar una columna huérfana.
 */
return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        // Columna e ÍNDICE se comprueban por separado: una aplicación interrumpida
        // puede haber dejado la columna creada y el índice no. `hasColumn` por sí solo
        // daría por completo un esquema a medias.
        if (! Schema::hasColumn('stripe_coin_purchases', 'fulfilment_backfill')) {
            Schema::table('stripe_coin_purchases', function (Blueprint $table) {
                $table->string('fulfilment_backfill', 40)->nullable()->after('failure_code');
            });
        }

        if (! $this->indexExists('stripe_coin_purchases', 'stripe_coin_purchases_fulfilment_backfill_index')) {
            Schema::table('stripe_coin_purchases', function (Blueprint $table) {
                $table->index('fulfilment_backfill');
            });
        }

        DB::table('stripe_coin_purchases')
            ->whereNull('fulfilled_at')
            ->whereIn('status', StripeCoinPurchase::FULFILLED_STATUSES)
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($purchases) {
                $this->backfillChunk($purchases->all());
            });
    }

    /**
     * Reversión CONSERVADORA.
     *
     * Si existe cualquier marca financiera (`ledger_confirmed` o `evidence_conflict`),
     * el rollback ABORTA en voz alta en vez de borrarla. Limpiar `fulfilled_at` de una
     * compra histórica ya acreditada la volvería cumplible otra vez: la siguiente
     * reentrega de Stripe crearía un segundo RevenueEvent y descuadraría la
     * contabilidad. Borrar `evidence_conflict` perdería la lista de filas que aún
     * requieren reconciliación manual.
     *
     * Es decir: esta migración es reversible SOLO mientras no haya tocado datos. Se
     * asume a propósito — preservar evidencia financiera vale más que un `down()`
     * cómodo. Para revertirla de verdad hay que reconciliar y limpiar a mano, con una
     * decisión humana registrada.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('stripe_coin_purchases', 'fulfilment_backfill')) {
            return;
        }

        $marked = DB::table('stripe_coin_purchases')
            ->whereNotNull('fulfilment_backfill')
            ->count();

        if ($marked > 0) {
            throw new RuntimeException(
                "Rollback abortado: {$marked} compra(s) tienen marca de backfill financiero. ".
                'Revertir borraría evidencia de acreditación y permitiría una doble acreditación. '.
                'Reconcilia y limpia manualmente antes de revertir.'
            );
        }

        // Sin marcas: nada financiero que perder, se revierte el esquema limpiamente.
        if ($this->indexExists('stripe_coin_purchases', 'stripe_coin_purchases_fulfilment_backfill_index')) {
            Schema::table('stripe_coin_purchases', function (Blueprint $table) {
                $table->dropIndex(['fulfilment_backfill']);
            });
        }

        Schema::table('stripe_coin_purchases', function (Blueprint $table) {
            $table->dropColumn('fulfilment_backfill');
        });
    }

    /**
     * Evalúa un lote con DOS consultas agregadas en vez de dos por compra.
     *
     * @param  list<object>  $purchases
     */
    private function backfillChunk(array $purchases): void
    {
        $sessions = array_values(array_filter(array_map(
            fn ($p) => $p->stripe_checkout_session_id ?: null,
            $purchases,
        )));

        $coinsByKey = [];
        $revenueBySession = [];

        if ($sessions) {
            $keys = array_map(fn ($s) => "stripe:{$s}", $sessions);

            foreach (DB::table('coin_transactions')->whereIn('idempotency_key', $keys)
                ->get(['user_id', 'currency', 'amount', 'type', 'idempotency_key', 'created_at']) as $tx) {
                $coinsByKey[(string) $tx->idempotency_key][] = $tx;
            }

            foreach (DB::table('revenue_events')->whereIn('stripe_object_id', $sessions)
                ->where('category', 'coin_purchase')
                ->get(['user_id', 'category', 'gross_usd', 'stripe_object_id']) as $revenue) {
                $revenueBySession[(string) $revenue->stripe_object_id][] = $revenue;
            }
        }

        foreach ($purchases as $purchase) {
            $session = (string) ($purchase->stripe_checkout_session_id ?? '');

            $evidence = CoinPurchaseLedgerEvidence::evaluate(
                $purchase,
                $coinsByKey["stripe:{$session}"] ?? [],
                $revenueBySession[$session] ?? [],
            );

            if ($evidence['verdict'] === CoinPurchaseLedgerEvidence::VERDICT_UNTOUCHED) {
                continue;
            }

            DB::table('stripe_coin_purchases')->where('id', $purchase->id)->update(array_filter([
                'fulfilled_at' => $evidence['fulfilled_at'],
                'fulfilment_backfill' => $evidence['verdict'],
                'updated_at' => now(),
            ], fn ($v) => $v !== null));
        }
    }

    /** ¿Existe el índice? Portable entre PostgreSQL y SQLite. */
    private function indexExists(string $table, string $index): bool
    {
        try {
            return in_array($index, array_column(Schema::getIndexes($table), 'name'), true);
        } catch (Throwable) {
            return false;
        }
    }
};
