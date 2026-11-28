<?php

namespace App\Console\Commands;

use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\CreatorCoinTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeChargeReversalState;
use App\Models\StripeCoinPurchase;
use App\Models\StripePaymentReversal;
use App\Services\CreatorLedgerService;
use App\Support\CoinPurchaseLedgerEvidence;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reconciliación READ-ONLY del flujo de reversiones.
 *
 * Existe porque `stripe_payment_reversals` vacío NO demuestra que no haya historia:
 * las reversiones anteriores a estas tablas solo dejaron RevenueEvent y
 * CoinTransaction, y el agregado por cargo ni siquiera existía. Este comando reúne
 * TODAS las fuentes y enumera lo que un humano debe revisar antes de dar por buenos
 * los webhooks nuevos.
 *
 * NO escribe nada: ni crea agregados, ni vincula compras, ni corrige importes.
 * Salida distinta de cero cuando hay algo que reconciliar.
 */
class AuditPaymentReversals extends Command
{
    /**
     * Antigüedad, en horas, a partir de la cual una compra `pending_charge` deja de
     * considerarse un pago asíncrono en curso y pasa a ser un hallazgo. Los métodos de
     * pago diferidos de Stripe se liquidan en horas o pocos días; 24 h es un margen
     * conservador y se puede ajustar con `--pending-hours`.
     */
    public const PENDING_CHARGE_GRACE_HOURS = 24;

    /** Agrupador de rastros financieros históricos que no traen `charge id`. */
    public const UNKNOWN_CHARGE = '(sin charge id)';

    protected $signature = 'billing:audit-payment-reversals
        {--charge= : Auditar solo este stripe_charge_id}
        {--pending-hours= : Horas de gracia para compras pending_charge (por defecto 24)}';

    protected $description = 'Audita (sin modificar nada) la coherencia de compras, agregados y reversiones por cargo.';

    /** @var list<array{0:string,1:string,2:string}> */
    private array $findings = [];

    public function handle(): int
    {
        $only = $this->option('charge');

        $reversals = $this->scoped(StripePaymentReversal::query()->orderBy('id'), $only, 'stripe_charge_id')->get();
        $states = $this->scoped(StripeChargeReversalState::query(), $only, 'stripe_charge_id')->get();
        $purchases = $this->scoped(StripeCoinPurchase::query(), $only, 'stripe_charge_id')->get();
        $legacy = $this->legacyFinancialCharges($only);

        $charges = collect()
            ->merge($reversals->pluck('stripe_charge_id'))
            ->merge($states->pluck('stripe_charge_id'))
            ->merge($purchases->pluck('stripe_charge_id'))
            ->merge($legacy->keys())
            ->filter()
            ->unique()
            ->values();

        $this->auditPurchases($purchases);
        $this->auditFulfilmentBackfill($only);

        $statesByCharge = $states->keyBy('stripe_charge_id');
        $purchasesByCharge = $purchases->whereNotNull('stripe_charge_id')->keyBy('stripe_charge_id');

        // Las reversiones SIN charge id no pueden desaparecer del informe: se agrupan
        // bajo la clave sintética para que sigan auditándose.
        $reversalsByCharge = $reversals
            ->groupBy(fn ($row) => $row->stripe_charge_id ?: self::UNKNOWN_CHARGE);

        if ($reversalsByCharge->has(self::UNKNOWN_CHARGE) && ! $charges->contains(self::UNKNOWN_CHARGE)) {
            $charges->push(self::UNKNOWN_CHARGE);
        }

        foreach ($charges as $chargeId) {
            $this->auditCharge(
                (string) $chargeId,
                $reversalsByCharge->get($chargeId, collect()),
                $statesByCharge->get($chargeId),
                $purchasesByCharge->get($chargeId),
                (array) $legacy->get($chargeId, []),
            );
        }

        $this->info(sprintf(
            'Auditados %d cargos: %d compras, %d agregados, %d filas de reversión, %d con rastro legacy.',
            $charges->count(), $purchases->count(), $states->count(), $reversals->count(), $legacy->count(),
        ));

        if (! $this->findings) {
            $this->info('Sin discrepancias: compras, agregados y reversiones son coherentes.');

            return self::SUCCESS;
        }

        $this->table(['stripe_charge_id', 'hallazgo', 'detalle'], $this->findings);
        $this->warn(count($this->findings).' discrepancia(s) requieren revisión MANUAL. Este comando no corrige nada.');

        return self::FAILURE;
    }

    private function scoped(Builder $query, ?string $only, string $column): Builder
    {
        return $only ? $query->where($column, $only) : $query;
    }

    private function finding(string $chargeId, string $code, string $detail): void
    {
        $this->findings[] = [$chargeId, $code, $detail];
    }

    private function pendingGraceHours(): int
    {
        $option = $this->option('pending-hours');

        return is_numeric($option) && (int) $option >= 0
            ? (int) $option
            : self::PENDING_CHARGE_GRACE_HOURS;
    }

    /**
     * Rastro financiero HISTÓRICO por cargo, con independencia de que exista una fila
     * en `stripe_payment_reversals`: eventos contables de refund/dispute, movimientos
     * de monedero y clawbacks de creador.
     *
     * @return Collection<string,array<string,int>>
     */
    private function legacyFinancialCharges(?string $only): Collection
    {
        $tally = [];

        // Un rastro financiero SIN charge id no puede descartarse: descartarlo producía
        // un resultado "limpio" falso. Se agrupa bajo una clave sintética para que
        // aparezca igualmente en el informe y obligue a reconciliar a mano.
        $bump = function (?string $charge, string $key) use (&$tally, $only): void {
            if (! $charge) {
                if ($only) {
                    return; // se está auditando un cargo concreto
                }
                $tally[self::UNKNOWN_CHARGE][$key] = ($tally[self::UNKNOWN_CHARGE][$key] ?? 0) + 1;

                return;
            }
            if ($only && $charge !== $only) {
                return;
            }
            $tally[$charge][$key] = ($tally[$charge][$key] ?? 0) + 1;
        };

        RevenueEvent::whereIn('meta->type', ['refund', 'dispute'])
            ->get(['id', 'meta'])
            ->each(fn ($e) => $bump($e->meta['charge_id'] ?? null, 'revenue_events'));

        CoinTransaction::where('type', 'refund')
            ->get(['id', 'meta'])
            ->each(fn ($t) => $bump($t->meta['charge'] ?? null, 'coin_transactions'));

        CreatorCoinTransaction::where('source', 'clawback')
            ->get(['id', 'meta'])
            ->each(fn ($t) => $bump($t->meta['charge'] ?? null, 'creator_clawbacks'));

        return collect($tally);
    }

    /**
     * Revalida el BACKFILL de cumplimiento, recalculando exactamente la misma evidencia
     * que exigió la migración (misma clase `CoinPurchaseLedgerEvidence`). Si divergiera,
     * un backfill incorrecto pasaría desapercibido.
     *
     * Estrictamente read-only. No imprime PII ni payloads: solo ids técnicos y motivos.
     * Recorre en lotes con `chunkById` y dos consultas agregadas por lote.
     */
    private function auditFulfilmentBackfill(?string $only): void
    {
        if (! Schema::hasColumn('stripe_coin_purchases', 'fulfilment_backfill')) {
            return; // la migración de backfill aún no está aplicada en este entorno
        }

        $query = DB::table('stripe_coin_purchases')
            ->where(function ($q) {
                $q->whereNotNull('fulfilment_backfill')
                    ->orWhereIn('status', StripeCoinPurchase::FULFILLED_STATUSES);
            })
            ->orderBy('id');

        if ($only) {
            $query->where('stripe_charge_id', $only);
        }

        $query->chunkById(500, function ($rows) {
            $sessions = array_values(array_filter($rows->pluck('stripe_checkout_session_id')->all()));
            $coinsByKey = [];
            $revenueBySession = [];

            if ($sessions) {
                foreach (DB::table('coin_transactions')
                    ->whereIn('idempotency_key', array_map(fn ($s) => "stripe:{$s}", $sessions))
                    ->get(['user_id', 'currency', 'amount', 'type', 'idempotency_key', 'created_at']) as $tx) {
                    $coinsByKey[(string) $tx->idempotency_key][] = $tx;
                }
                foreach (DB::table('revenue_events')
                    ->whereIn('stripe_object_id', $sessions)
                    ->where('category', 'coin_purchase')
                    ->get(['user_id', 'category', 'gross_usd', 'stripe_object_id']) as $revenue) {
                    $revenueBySession[(string) $revenue->stripe_object_id][] = $revenue;
                }
            }

            foreach ($rows as $row) {
                $this->auditBackfillRow($row, $coinsByKey, $revenueBySession);
            }
        });
    }

    /**
     * @param  array<string,list<object>>  $coinsByKey
     * @param  array<string,list<object>>  $revenueBySession
     */
    private function auditBackfillRow(object $row, array $coinsByKey, array $revenueBySession): void
    {
        $label = (string) ($row->stripe_charge_id ?? "(sin charge) compra #{$row->id}");
        $session = (string) ($row->stripe_checkout_session_id ?? '');
        $marker = $row->fulfilment_backfill;

        // MARCADOR DESCONOCIDO. Solo son válidos exactamente `null`,
        // `ledger_confirmed` y `evidence_conflict`. Cualquier otra cosa —cadena vacía,
        // mayúsculas, espacios, un valor inventado— es un estado que este sistema no
        // sabe interpretar y NUNCA puede acabar en «Sin discrepancias». Solo se
        // imprime el id técnico y el valor: sin PII ni payloads.
        $known = [null, StripeCoinPurchase::BACKFILL_LEDGER, StripeCoinPurchase::BACKFILL_CONFLICT];
        if (! in_array($marker, $known, true)) {
            $this->finding($label, 'backfill_marcador_desconocido', sprintf(
                'compra #%d: marcador %s no reconocido',
                $row->id,
                $marker === null ? 'null' : '"'.$marker.'"',
            ));

            return; // no se interpreta nada más a partir de un marcador ilegible
        }

        $evidence = CoinPurchaseLedgerEvidence::evaluate(
            $row,
            $coinsByKey["stripe:{$session}"] ?? [],
            $revenueBySession[$session] ?? [],
        );

        // Traduce el motivo técnico a un hallazgo estable y sin datos personales.
        $map = [
            'coin_transaction_de_otro_usuario' => 'backfill_usuario_contradictorio',
            'revenue_event_de_otro_usuario' => 'backfill_usuario_contradictorio',
            'coin_transaction_con_monedas_distintas' => 'backfill_monedas_contradictorias',
            'revenue_event_con_importe_distinto' => 'backfill_importe_contradictorio',
            'revenue_event_duplicado' => 'backfill_revenue_duplicado',
            'coin_transaction_duplicada' => 'backfill_coin_transaction_duplicada',
            'coin_transaction_ausente' => 'backfill_evidencia_faltante',
            'revenue_event_ausente' => 'backfill_evidencia_faltante',
        ];

        if ($marker === StripeCoinPurchase::BACKFILL_LEDGER) {
            // Marcada como acreditada: la evidencia DEBE seguir sosteniéndolo.
            if ($evidence['verdict'] !== CoinPurchaseLedgerEvidence::VERDICT_LEDGER) {
                foreach (array_unique(array_map(fn ($r) => $map[$r] ?? 'backfill_evidencia_faltante', $evidence['reasons'])) as $code) {
                    $this->finding($label, $code, "compra #{$row->id}");
                }
            }
            if ($row->fulfilled_at === null) {
                $this->finding($label, 'backfill_fulfilled_at_ausente', "compra #{$row->id}");
            }

            return;
        }

        if ($marker === StripeCoinPurchase::BACKFILL_CONFLICT) {
            $this->finding($label, 'backfill_evidencia_conflictiva', "compra #{$row->id}: reconciliación manual");

            if ($row->fulfilled_at !== null) {
                $this->finding($label, 'backfill_marcador_incompatible', "compra #{$row->id}: conflicto con fulfilled_at fijado");
            }

            return;
        }

        // Sin marcador y en estado de acreditación pero SIN `fulfilled_at`: es una
        // redelivery peligrosa — la próxima entrega la reclamaría y duplicaría la
        // contabilidad. Debería llevar marcador del backfill y no lo tiene.
        //
        // Una fila con `fulfilled_at` y sin marcador es una compra normal del flujo
        // nuevo (el cumplimiento fijó la fecha en su propia transacción): no requiere
        // evidencia de backfill y no se reporta.
        if ($row->fulfilled_at === null
            && in_array((string) $row->status, StripeCoinPurchase::FULFILLED_STATUSES, true)) {
            $this->finding($label, 'backfill_conflict_no_reportado', "compra #{$row->id}: estado {$row->status} sin fulfilled_at ni marcador");
        }
    }

    /** @param  Collection<int,StripeCoinPurchase>  $purchases */
    private function auditPurchases(Collection $purchases): void
    {
        foreach ($purchases as $purchase) {
            $label = (string) ($purchase->stripe_charge_id ?? "(sin charge) compra #{$purchase->id}");

            if (! $purchase->stripe_charge_id) {
                // Una compra sin charge NO es corrupción por sí sola: puede esperar el
                // pago (`pending_payment`), esperar el charge de un pago ya cobrado
                // (`pending_charge`), haber fallado un intento (`payment_failed`) o
                // estar muerta (`failed`). Solo se reporta lo imposible o lo vencido.
                $waitingStatuses = [
                    StripeCoinPurchase::STATUS_PENDING_PAYMENT,
                    StripeCoinPurchase::STATUS_PAYMENT_FAILED,
                    StripeCoinPurchase::STATUS_PENDING_CHARGE,
                    StripeCoinPurchase::STATUS_FAILED,
                ];
                $contradictory = ! in_array($purchase->status, $waitingStatuses, true)
                    || ($purchase->isFulfilled() && $purchase->status !== StripeCoinPurchase::STATUS_PENDING_CHARGE);
                $unlinkable = ! $purchase->stripe_payment_intent_id && ! $purchase->stripe_checkout_session_id;
                // La gracia solo aplica a lo que YA se cobró y aún no tiene charge.
                $expired = $purchase->status === StripeCoinPurchase::STATUS_PENDING_CHARGE
                    && $purchase->created_at !== null
                    && $purchase->created_at->lt(now()->subHours($this->pendingGraceHours()));

                if ($expired || $contradictory || $unlinkable) {
                    $this->finding($label, 'compra_pending_charge_vencida', $unlinkable
                        ? 'sin payment intent ni session: no puede enlazarse'
                        : "estado {$purchase->status}, creada {$purchase->created_at}");
                }
            }

            // Cumplimiento y estado deben ser coherentes entre sí.
            if ($purchase->status === StripeCoinPurchase::STATUS_CONFIRMED
                && $purchase->stripe_charge_id && ! $purchase->isFulfilled()) {
                $this->finding($label, 'confirmed_sin_fulfilled_at', 'estado confirmado pero sin cumplimiento registrado');
            }
            if ($purchase->status === StripeCoinPurchase::STATUS_FAILED && $purchase->isFulfilled()) {
                $this->finding($label, 'failed_con_fulfilled_at', "cumplida el {$purchase->fulfilled_at}");
            }
            if ($purchase->status === StripeCoinPurchase::STATUS_PENDING_CHARGE && ! $purchase->isFulfilled()) {
                $this->finding($label, 'pending_charge_sin_fulfilled_at', 'histórica sin backfill o sin acreditar');
            }
            if ($purchase->fulfilment_backfill === StripeCoinPurchase::BACKFILL_CONFLICT) {
                $this->finding($label, 'backfill_sin_evidencia', 'requiere reconciliación manual antes de cumplirse');
            }
            if ((int) $purchase->original_amount_cents <= 0) {
                $this->finding($label, 'compra_con_importe_invalido', (string) $purchase->original_amount_cents);
            }
            if ((int) $purchase->base_coins < 0 || (int) $purchase->bonus_coins < 0) {
                $this->finding($label, 'compra_con_monedas_negativas', "{$purchase->base_coins}/{$purchase->bonus_coins}");
            }
            if ((int) $purchase->total_coins !== (int) $purchase->base_coins + (int) $purchase->bonus_coins) {
                $this->finding($label, 'compra_total_no_es_suma', (string) $purchase->total_coins);
            }
            if ((int) $purchase->total_coins <= 0) {
                $this->finding($label, 'compra_sin_monedas', (string) $purchase->total_coins);
            }
        }

        // Un mismo charge jamás puede pertenecer a dos compras (lo garantiza el unique,
        // pero se comprueba igualmente: un despliegue viejo pudo no tenerlo).
        $purchases->whereNotNull('stripe_charge_id')
            ->groupBy('stripe_charge_id')
            ->filter(fn ($g) => $g->count() > 1)
            ->each(fn ($g, $charge) => $this->finding((string) $charge, 'charge_con_varias_compras', (string) $g->count()));
    }

    /**
     * @param  Collection<int,StripePaymentReversal>  $group
     * @param  array<string,int>  $legacy
     */
    private function auditCharge(
        string $chargeId,
        Collection $group,
        ?StripeChargeReversalState $state,
        ?StripeCoinPurchase $purchase,
        array $legacy,
    ): void {
        $applied = (int) $group->sum('applied_amount_cents');
        $coins = (int) $group->sum('applied_coins');

        // Rastro histórico sin las tablas nuevas: es exactamente lo que el servicio
        // trata como fail-closed, y aquí se enumera para poder reconciliarlo.
        if ($legacy && ! $state) {
            $this->finding($chargeId, 'historial_legacy_sin_agregado', json_encode($legacy));
        }
        if ($legacy && ! $purchase) {
            $this->finding($chargeId, 'historial_legacy_sin_compra', json_encode($legacy));
        }

        if ($group->isNotEmpty() && ! $state) {
            $this->finding($chargeId, 'reversales_sin_agregado', "aplicado {$applied}");
        }
        // Una reversión de SUSCRIPCIÓN no tiene —ni debe tener— StripeCoinPurchase:
        // no entrega monedas. Se reconoce porque ninguna de sus filas lleva paquete ni
        // monedas aplicadas. Exigirle una compra era un falso positivo.
        $looksLikeSubscription = $group->isNotEmpty()
            && $group->every(fn ($row) => $row->coin_package_id === null && (int) $row->applied_coins === 0);

        if ($group->isNotEmpty() && ! $purchase && ! $looksLikeSubscription) {
            $this->finding($chargeId, 'reversales_sin_compra', "aplicado {$applied}");
        }
        if ($state && $group->isEmpty() && (int) $state->total_applied_cents > 0) {
            $this->finding($chargeId, 'agregado_sin_reversales', (string) $state->total_applied_cents);
        }
        if ($purchase && ! $state && $group->isNotEmpty()) {
            $this->finding($chargeId, 'compra_sin_agregado', "compra #{$purchase->id}");
        }

        // Varios usuarios o paquetes para el mismo cargo: asociación mutable.
        foreach (['user_id' => 'charge_con_varios_usuarios', 'coin_package_id' => 'charge_con_varios_paquetes'] as $column => $code) {
            $distinct = $group->pluck($column)->filter()->unique()->values();
            if ($distinct->count() > 1) {
                $this->finding($chargeId, $code, $distinct->implode(' / '));
            }
        }

        foreach ($group as $row) {
            if (! $row->stripe_object_id) {
                $this->finding($chargeId, 'reversal_sin_object_id', "fila #{$row->id}");
            }
            if (! $row->stripe_charge_id) {
                $this->finding($chargeId, 'reversal_sin_charge_id', "fila #{$row->id}");
            }
            if ((int) $row->applied_amount_cents < 0 || (int) $row->applied_coins < 0) {
                $this->finding($chargeId, 'reversal_con_valores_negativos', "fila #{$row->id}");
            }
        }

        $originals = $group->pluck('original_amount_cents')->map(fn ($v) => (int) $v)->unique()->values();
        if ($originals->count() > 1) {
            $this->finding($chargeId, 'importe_original_divergente', $originals->implode(' / '));
        }

        $original = (int) ($purchase->original_amount_cents ?? $state?->original_amount_cents ?? $originals->max() ?? 0);

        if ($original <= 0 && ($group->isNotEmpty() || $state)) {
            $this->finding($chargeId, 'importe_original_invalido', (string) $original);
        } elseif ($original > 0 && $applied > $original) {
            $this->finding($chargeId, 'reversion_por_encima_del_cargo', "{$applied} > {$original}");
        }

        if (! $state) {
            return;
        }

        // Invariantes que en PostgreSQL son CHECK; en SQLite se comprueban aquí.
        if ((int) $state->total_applied_cents !== (int) $state->refund_applied_cents + (int) $state->dispute_applied_cents) {
            $this->finding($chargeId, 'total_no_es_suma_de_canales', sprintf(
                '%d != %d + %d',
                $state->total_applied_cents, $state->refund_applied_cents, $state->dispute_applied_cents,
            ));
        }
        foreach ([
            'refund_objects_cents', 'refund_checkpoint_cents', 'refund_applied_cents',
            'dispute_applied_cents', 'total_applied_cents', 'applied_coins',
        ] as $column) {
            if ((int) $state->{$column} < 0) {
                $this->finding($chargeId, 'agregado_con_valor_negativo', "{$column}={$state->{$column}}");
            }
        }
        if ($original > 0 && (int) $state->total_applied_cents > $original) {
            $this->finding($chargeId, 'agregado_por_encima_del_cargo', "{$state->total_applied_cents} > {$original}");
        }

        if ($state->stripe_coin_purchase_id === null && $state->association_fingerprint === null) {
            $this->finding($chargeId, 'agregado_sin_asociacion', (int) $state->total_applied_cents > 0
                ? 'con movimientos: NO enlazar automáticamente'
                : 'vacío: puede vincularse');
        }

        if ($purchase && $state->stripe_coin_purchase_id !== null
            && (int) $state->stripe_coin_purchase_id !== (int) $purchase->id) {
            $this->finding($chargeId, 'agregado_apunta_a_otra_compra', "{$state->stripe_coin_purchase_id} vs {$purchase->id}");
        }

        if ($purchase && $state->association_fingerprint !== null
            && ! hash_equals($purchase->associationFingerprint(), (string) $state->association_fingerprint)) {
            $this->finding($chargeId, 'huella_incompatible_con_la_compra', 'la asociación cambió');
        }

        if ((int) $state->total_applied_cents !== min($original ?: PHP_INT_MAX, $applied)) {
            $this->finding($chargeId, 'agregado_descuadrado', "estado {$state->total_applied_cents} vs filas {$applied}");
        }

        if ((int) $state->applied_coins !== $coins) {
            $this->finding($chargeId, 'monedas_descuadradas', "estado {$state->applied_coins} vs filas {$coins}");
        }

        // Redondeo: SIEMPRE contra las monedas de la compra, nunca contra el catálogo.
        $purchasedCoins = $purchase
            ? (int) $purchase->total_coins
            : (int) optional(CoinPackage::find($state->coin_package_id))->coins;

        if ($purchase && $original > 0) {
            $expected = CreatorLedgerService::proportionalCoins($purchasedCoins, (int) $state->total_applied_cents, $original);
            if ($expected !== (int) $state->applied_coins) {
                $this->finding($chargeId, 'redondeo_de_monedas_inesperado', "esperado {$expected} vs {$state->applied_coins}");
            }
        }
    }
}
