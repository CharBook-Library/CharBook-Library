<?php

namespace App\Services;

use App\Models\CreatorCoinTransaction;
use App\Models\CreatorEarning;
use App\Models\CreatorWallet;
use App\Models\RevenueEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Ledger de Creator Coins.
 * Las ganancias entran como "pending" (retención configurable contra
 * chargebacks) y un job diario las libera a "available".
 */
class CreatorLedgerService
{
    public function lockWallet(int $creatorId): CreatorWallet
    {
        CreatorWallet::firstOrCreate(['user_id' => $creatorId]);

        return CreatorWallet::where('user_id', $creatorId)->lockForUpdate()->first();
    }

    /** Acredita Creator Coins en estado pendiente (con retención). */
    public function creditPending(
        int $creatorId,
        int $coins,
        string $source,
        ?int $revenueEventId = null,
        ?string $idempotencyKey = null,
        array $meta = [],
        ?int $holdDays = null,
    ): ?CreatorCoinTransaction {
        if ($coins <= 0) {
            return null;
        }

        return DB::transaction(function () use ($creatorId, $coins, $source, $revenueEventId, $idempotencyKey, $meta, $holdDays) {
            if ($idempotencyKey) {
                $existing = CreatorCoinTransaction::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $this->assertSameCredit($existing, $creatorId, $source);
                }
            }

            $wallet = $this->lockWallet($creatorId);
            $holdDays ??= (int) PlatformSettings::get('payouts.hold_days');

            $wallet->increment('pending_coins', $coins);
            $wallet->increment('lifetime_coins', $coins);

            $tx = CreatorCoinTransaction::create([
                'creator_id' => $creatorId,
                'amount' => $coins,
                'status' => 'pending',
                'source' => $source,
                'available_at' => now()->addDays($holdDays),
                'revenue_event_id' => $revenueEventId,
                'idempotency_key' => $idempotencyKey,
                'meta' => $meta ?: null,
            ]);

            // Agregado diario para el panel del creador
            $usd = round($coins * self::usdPerGem(), 2);
            CreatorEarning::upsert(
                [['creator_id' => $creatorId, 'day' => today()->toDateString(), 'source' => $source, 'coins' => $coins, 'usd_value' => $usd, 'created_at' => now(), 'updated_at' => now()]],
                ['creator_id', 'day', 'source'],
                ['coins' => DB::raw('creator_earnings.coins + excluded.coins'), 'usd_value' => DB::raw('creator_earnings.usd_value + excluded.usd_value'), 'updated_at' => now()],
            );

            return $tx;
        });
    }

    public function creditPendingMicroUsd(
        int $creatorId,
        int $microUsd,
        string $source,
        ?int $revenueEventId = null,
        ?string $idempotencyKey = null,
        array $meta = [],
        ?int $holdDays = null,
    ): ?CreatorCoinTransaction {
        if ($microUsd <= 0) {
            return null;
        }

        return DB::transaction(function () use ($creatorId, $microUsd, $source, $revenueEventId, $idempotencyKey, $meta, $holdDays) {
            if ($idempotencyKey) {
                $existing = CreatorCoinTransaction::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $this->assertSameCredit($existing, $creatorId, $source);
                }
            }

            $wallet = $this->lockWallet($creatorId);
            $coinMicro = self::coinMicroUsd();
            $total = (int) $wallet->earnings_carry_micro + $microUsd;
            $coins = intdiv($total, $coinMicro);

            $wallet->forceFill(['earnings_carry_micro' => $total - ($coins * $coinMicro)])->save();

            if ($coins <= 0) {
                return null;
            }

            return $this->creditPending($creatorId, $coins, $source, $revenueEventId, $idempotencyKey, $meta, $holdDays);
        });
    }

    public function creditAdminGrant(
        int $creatorId,
        int $coins,
        string $idempotencyKey,
        array $meta = [],
    ): CreatorCoinTransaction {
        if ($coins <= 0) {
            throw ValidationException::withMessages(['amount' => ['La cantidad debe ser mayor a cero.']]);
        }

        try {
            return DB::transaction(function () use ($creatorId, $coins, $idempotencyKey, $meta) {
                $existing = CreatorCoinTransaction::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $this->assertSameGrant($existing, $creatorId, $coins);
                }

                $wallet = $this->lockWallet($creatorId);

                $existing = CreatorCoinTransaction::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $this->assertSameGrant($existing, $creatorId, $coins);
                }

                $usd = round($coins * self::usdPerGem(), 2);
                $event = RevenueEvent::create([
                    'category' => 'creator_grant',
                    'gross_usd' => 0,
                    'creator_usd' => $usd,
                    'platform_usd' => -$usd,
                    'creator_id' => $creatorId,
                    'meta' => array_filter([
                        'coins' => $coins,
                        'admin_id' => $meta['admin_id'] ?? null,
                    ], fn ($value) => $value !== null),
                ]);

                $wallet->increment('available_coins', $coins);
                $wallet->increment('lifetime_coins', $coins);

                return CreatorCoinTransaction::create([
                    'creator_id' => $creatorId,
                    'amount' => $coins,
                    'status' => 'available',
                    'source' => 'admin_grant',
                    'available_at' => now(),
                    'revenue_event_id' => $event->id,
                    'idempotency_key' => $idempotencyKey,
                    'meta' => $meta ?: null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $existing = CreatorCoinTransaction::where('idempotency_key', $idempotencyKey)->firstOrFail();

            return $this->assertSameGrant($existing, $creatorId, $coins);
        }
    }

    private function assertSameGrant(CreatorCoinTransaction $existing, int $creatorId, int $coins): CreatorCoinTransaction
    {
        $this->assertSameCredit($existing, $creatorId, 'admin_grant');

        if ((int) $existing->amount !== $coins) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Esta clave ya se usó en otra operación.'],
            ]);
        }

        return $existing;
    }

    public static function usdPerGem(): float
    {
        return PayoutService::usdPerGem() ?? (float) PlatformSettings::DEFAULTS['creator.coin_to_usd'];
    }

    public static function coinMicroUsd(): int
    {
        return max(1, (int) round(self::usdPerGem() * 1_000_000));
    }

    private function assertSameCredit(CreatorCoinTransaction $existing, int $creatorId, string $source): CreatorCoinTransaction
    {
        if ((int) $existing->creator_id !== $creatorId || $existing->source !== $source) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Esta clave ya se usó en otra operación.'],
            ]);
        }

        return $existing;
    }

    /**
     * Libera a "available" todo lo pendiente cuya retención venció. Devuelve filas
     * liberadas.
     *
     * ORDEN DE LOCKS — (1) `creator_coin_transactions` por id ascendente, (2)
     * `creator_wallets`. Es el MISMO orden que usa `clawbackBuyerUnlockEarnings`.
     * Antes este método bloqueaba primero el monedero y después tocaba las
     * transacciones, mientras el clawback lo hacía al revés: un AB-BA clásico entre
     * el job diario y un refund concurrente. Ninguna prueba de esta suite demuestra
     * ausencia de deadlocks en PostgreSQL — esto solo alinea el orden.
     */
    public function releaseMatured(): int
    {
        $due = CreatorCoinTransaction::where('status', 'pending')
            ->where('available_at', '<=', now())
            ->orderBy('id')
            ->get()
            ->groupBy('creator_id');

        $released = 0;
        foreach ($due as $creatorId => $txs) {
            DB::transaction(function () use ($creatorId, $txs, &$released) {
                // (1) Primero las transacciones, en orden determinista por id.
                $locked = CreatorCoinTransaction::whereIn('id', $txs->pluck('id'))
                    ->where('status', 'pending')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($locked->isEmpty()) {
                    return; // otro worker las liberó entre la lectura y el lock
                }

                // (2) Después el monedero del creador.
                $wallet = $this->lockWallet($creatorId);
                $sum = $locked->sum('amount');

                CreatorCoinTransaction::whereIn('id', $locked->pluck('id'))->update(['status' => 'available']);
                $wallet->decrement('pending_coins', $sum);
                $wallet->increment('available_coins', $sum);
                $released += $locked->count();
            });
        }

        return $released;
    }

    /**
     * Clawback por reembolso/disputa: revierte primero pendiente, luego disponible.
     * Si el creador ya retiró las ganancias, el faltante queda como deuda EXPLÍCITA
     * (available_coins negativo, registrado y logueado) — nunca un descuadre silencioso;
     * lo cubrirán ganancias futuras antes de poder retirar de nuevo.
     *
     * Devuelve el desglose de lo revertido.
     */
    public function clawback(int $creatorId, int $coins, array $meta = [], ?string $idempotencyKey = null): array
    {
        if ($coins <= 0) {
            return ['from_pending' => 0, 'from_available' => 0, 'debt' => 0];
        }

        return DB::transaction(function () use ($creatorId, $coins, $meta, $idempotencyKey) {
            // Clave DURABLE por objeto de reversión: dos entregas del mismo refund o
            // dispute no pueden clawbackear dos veces (unique en la columna).
            if ($idempotencyKey) {
                $existing = CreatorCoinTransaction::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return [
                        'from_pending' => (int) ($existing->meta['from_pending'] ?? 0),
                        'from_available' => (int) ($existing->meta['from_available'] ?? 0),
                        'debt' => (int) ($existing->meta['debt'] ?? 0),
                        'duplicate' => true,
                    ];
                }
            }

            $wallet = $this->lockWallet($creatorId);

            $fromPending = min($coins, max(0, $wallet->pending_coins));
            $remainder = $coins - $fromPending;
            // El resto sale de disponible aunque lo deje negativo (deuda explícita).
            $debt = max(0, $remainder - max(0, $wallet->available_coins));

            $wallet->update([
                'pending_coins' => $wallet->pending_coins - $fromPending,
                'available_coins' => $wallet->available_coins - $remainder,
            ]);

            CreatorCoinTransaction::create([
                'creator_id' => $creatorId,
                'amount' => -$coins,
                'status' => 'reversed',
                'source' => 'clawback',
                'idempotency_key' => $idempotencyKey,
                'meta' => array_merge($meta, [
                    'from_pending' => $fromPending,
                    'from_available' => $remainder,
                    'debt' => $debt,
                ]),
            ]);

            if ($debt > 0) {
                Log::channel('payments')->warning("[clawback] creador {$creatorId}: deuda de {$debt} Creator Coins (ya retiradas). available_coins negativo; se cubrirá con ganancias futuras.");
            }

            return ['from_pending' => $fromPending, 'from_available' => $remainder, 'debt' => $debt];
        });
    }

    /**
     * Monedas proporcionales con redondeo half-up y aritmética ENTERA:
     *   round(coins × applied / original) = (2·coins·applied + original) div (2·original)
     *
     * Es la ÚNICA regla de redondeo del sistema de reversiones (la usa también
     * StripeService para el monedero del comprador), de modo que el objetivo y lo ya
     * revertido nunca difieran por deriva de coma flotante.
     */
    public static function proportionalCoins(int $coins, int $appliedCents, int $originalCents): int
    {
        if ($coins <= 0 || $appliedCents <= 0 || $originalCents <= 0) {
            return 0;
        }
        if ($appliedCents >= $originalCents) {
            return $coins;
        }
        // Si el producto pudiera desbordar, se degrada a coma flotante explícitamente
        // en vez de envolver silenciosamente a negativo.
        if ($coins > intdiv(PHP_INT_MAX - $originalCents, 2 * $appliedCents)) {
            return (int) floor($coins * ($appliedCents / $originalCents) + 0.5);
        }

        return intdiv(2 * $coins * $appliedCents + $originalCents, 2 * $originalCents);
    }

    /**
     * Revierte las ganancias de Creator Coins generadas por los desbloqueos de un
     * comprador cuya compra de monedas fue reembolsada/disputada. Cierra el vector
     * de fraude: comprar monedas → desbloquear a un creador cómplice → pedir refund.
     *
     * ACUMULATIVO y en CENTAVOS: el objetivo es la porción $appliedCents/$originalCents
     * del cargo. Solo se aplica el delta frente a lo ya revertido, así que refund +
     * dispute sobre el mismo cargo nunca clawbackean dos veces lo mismo.
     *
     * LOCKS (orden documentado, dentro de la transacción de reversión):
     *   3. earnings originales del comprador, SIEMPRE ordenadas por id ascendente
     *   4. wallet de cada creador (vía clawback → lockWallet)
     * El `orderBy('id')` es lo que evita que dos reversiones del mismo comprador
     * tomen las mismas filas en orden inverso y se bloqueen mutuamente.
     */
    public function clawbackBuyerUnlockEarnings(
        int $buyerId,
        int $appliedCents,
        int $originalCents,
        string $reversalKey,
        array $eventMeta = [],
    ): array {
        if ($appliedCents <= 0 || $originalCents <= 0) {
            return [];
        }
        $appliedCents = min($appliedCents, $originalCents);

        // El filtro por reader_id vive en `meta` (JSON portable entre PostgreSQL y
        // SQLite), así que primero se identifican los ids y DESPUÉS se releen bajo
        // lock: así el FOR UPDATE recae exactamente en esas filas y en orden fijo.
        $candidateIds = CreatorCoinTransaction::whereIn('source', ['unlock', 'work_purchase'])
            ->where('amount', '>', 0)
            ->whereIn('status', ['pending', 'available', 'reversed'])
            ->orderBy('id')
            ->get(['id', 'meta'])
            ->filter(fn ($t) => (int) ($t->meta['reader_id'] ?? 0) === $buyerId)
            ->pluck('id')
            ->all();

        if (! $candidateIds) {
            return [];
        }

        // NO se excluyen las ya revertidas parcialmente: la reversión es ACUMULATIVA,
        // así que un refund del 30 % seguido de otro del 20 % debe poder recuperar el
        // 20 % restante (antes un booleano `refund_reversed` las marcaba como
        // totalmente revertidas al primer clawback parcial e impedía recuperar nada).
        $txs = CreatorCoinTransaction::whereIn('id', $candidateIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $reversedFraction = round($appliedCents / $originalCents, 6);
        $results = [];

        foreach ($txs->groupBy('creator_id') as $creatorId => $group) {
            // Objetivo y ya-revertido se calculan con el MISMO redondeo entero por
            // transacción, así que el acumulado no acarrea deriva.
            $target = 0;
            $already = 0;
            $perTx = [];
            foreach ($group as $orig) {
                $coins = self::proportionalCoins((int) $orig->amount, $appliedCents, $originalCents);
                $perTx[$orig->id] = $coins;
                $target += $coins;
                $already += (int) ($orig->meta['reversed_coins'] ?? 0);
            }

            $delta = $target - $already;
            if ($delta <= 0) {
                continue; // ya revertido hasta (o por encima de) este objetivo
            }

            // Clave durable POR OBJETO de reversión (refund/dispute), no por entrega
            // del webhook: dos entregas del mismo refund no clawbackean dos veces.
            $breakdown = $this->clawback((int) $creatorId, $delta, array_merge($eventMeta, [
                'reason' => 'buyer_refund',
                'buyer_id' => $buyerId,
                'applied_amount_cents' => $appliedCents,
                'original_amount_cents' => $originalCents,
                'delta_coins' => $delta,
            ]), "clawback:{$reversalKey}:{$creatorId}");

            foreach ($group as $orig) {
                $meta = $orig->meta ?? [];
                $meta['reversed_coins'] = $perTx[$orig->id];
                $meta['reversed_fraction'] = $reversedFraction;
                $meta['refund_reversed'] = $appliedCents >= $originalCents;
                $orig->update(['meta' => $meta]);
            }

            $results[] = ['creator_id' => (int) $creatorId, 'clawed' => $delta] + $breakdown;
        }

        return $results;
    }

    /** Debita saldo disponible para un retiro. Lanza si no alcanza. */
    public function debitForPayout(int $creatorId, int $coins, int $payoutId): CreatorCoinTransaction
    {
        return DB::transaction(function () use ($creatorId, $coins, $payoutId) {
            $wallet = $this->lockWallet($creatorId);

            if ($wallet->available_coins < $coins) {
                throw ValidationException::withMessages(['payout' => ['Saldo disponible insuficiente.']]);
            }

            $wallet->decrement('available_coins', $coins);

            return CreatorCoinTransaction::create([
                'creator_id' => $creatorId,
                'amount' => -$coins,
                'status' => 'paid_out',
                'source' => 'payout',
                'meta' => ['payout_id' => $payoutId],
            ]);
        });
    }

    public function reversePayoutDebit(int $creatorId, int $coins, int $payoutId, int $debitId, string $reason): CreatorCoinTransaction
    {
        return DB::transaction(function () use ($creatorId, $coins, $payoutId, $debitId, $reason) {
            $key = "payout-reversal:{$payoutId}:{$debitId}";
            $existing = CreatorCoinTransaction::where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }

            $wallet = $this->lockWallet($creatorId);
            $wallet->increment('available_coins', $coins);

            return CreatorCoinTransaction::create([
                'creator_id' => $creatorId,
                'amount' => $coins,
                'status' => 'available',
                'source' => 'payout_reversal',
                'idempotency_key' => $key,
                'meta' => ['payout_id' => $payoutId, 'debit_id' => $debitId, 'reason' => $reason],
            ]);
        });
    }
}
