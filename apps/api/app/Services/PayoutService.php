<?php

namespace App\Services;

use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Models\User;
use App\Services\Alerts\AlertCenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayoutService
{
    public const UNCONFIRMED_PREFIX = 'Sin confirmar: ';

    public const WAITING_FUNDS_PREFIX = 'Esperando fondos: ';

    public const ON_HOLD_PREFIX = 'En pausa: ';

    public const MIN_MXN_PER_USD = 10;

    public const MAX_MXN_PER_USD = 40;

    public const MIN_USD_PER_GEM = 0.005;

    public const MAX_USD_PER_GEM = 0.02;

    public function __construct(private readonly CreatorLedgerService $ledger) {}

    public static function usdPerGem(): ?float
    {
        $value = (float) PlatformSettings::get('creator.coin_to_usd');

        return $value >= self::MIN_USD_PER_GEM && $value <= self::MAX_USD_PER_GEM ? $value : null;
    }

    public function settlement(): array
    {
        $currency = strtolower((string) (PlatformSettings::get('payouts.currency') ?? 'usd'));
        $rate = $currency === 'usd' ? 1.0 : (float) PlatformSettings::get('payouts.usd_exchange_rate');
        $configured = $currency === 'usd' || ($rate >= self::MIN_MXN_PER_USD && $rate <= self::MAX_MXN_PER_USD);

        return [
            'currency' => $currency,
            'rate' => $configured ? $rate : null,
            'configured' => $configured,
        ];
    }

    public function toLocal(float $usd, ?array $settlement = null): ?float
    {
        $settlement ??= $this->settlement();
        if (! $settlement['rate'] || $usd <= 0) {
            return $settlement['rate'] ? 0.0 : null;
        }

        return floor(round($usd * $settlement['rate'] * 100, 6)) / 100;
    }

    public function request(User $creator, string $trigger = 'manual'): Payout
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            throw ValidationException::withMessages([
                'payout' => ['Los retiros están temporalmente desactivados.'],
            ]);
        }

        $settlement = $this->settlement();
        $coinToUsd = self::usdPerGem();
        if (! $settlement['configured'] || $coinToUsd === null) {
            throw ValidationException::withMessages(['payout' => ['Los retiros se están configurando. Inténtalo más tarde.']]);
        }

        return DB::transaction(function () use ($creator, $trigger, $settlement, $coinToUsd) {
            $wallet = $this->ledger->lockWallet($creator->id);

            $this->assertAccountActive($creator);
            $this->assertIdentityReady($creator->fresh() ?? $creator, $wallet);

            if (! $wallet->payouts_enabled) {
                throw ValidationException::withMessages(['payout' => ['Conecta tu cuenta bancaria con Stripe antes de retirar.']]);
            }

            $maxPerWeek = max(1, (int) PlatformSettings::get('payouts.max_per_week'));
            $recent = Payout::where('creator_id', $creator->id)
                ->whereNotIn('status', ['failed', 'rejected'])
                ->where('created_at', '>=', now()->subWeek())
                ->count();
            if ($recent >= $maxPerWeek) {
                throw ValidationException::withMessages(['payout' => ["Máximo {$maxPerWeek} retiro(s) por semana."]]);
            }

            $minUsd = (float) PlatformSettings::get('payouts.min_usd');
            $feePct = (float) PlatformSettings::get('payouts.fee_pct');

            $coins = (int) $wallet->available_coins;
            $amountUsd = round($coins * $coinToUsd, 2);
            if ($coins <= 0 || $amountUsd < $minUsd) {
                $minGems = number_format((int) ceil(round($minUsd / max($coinToUsd, 0.000001), 6)));
                $min = number_format($minUsd, 2);
                $have = number_format(max(0, $coins));
                throw ValidationException::withMessages(['payout' => ["El retiro mínimo es de {$minGems} CharGemas ({$min} USD). Tienes {$have} CharGemas disponibles."]]);
            }

            $feeUsd = round($amountUsd * $feePct / 100, 2);

            $payout = Payout::create([
                'creator_id' => $creator->id,
                'coins_converted' => $coins,
                'amount_usd' => $amountUsd,
                'fee_usd' => $feeUsd,
                'currency' => $settlement['currency'],
                'exchange_rate' => $settlement['rate'],
                'amount_local' => $this->toLocal($amountUsd - $feeUsd, $settlement),
                'status' => 'requested',
                'trigger' => $trigger,
            ]);

            $debit = $this->ledger->debitForPayout($creator->id, $coins, $payout->id);
            $payout->forceFill(['ledger_debit_id' => $debit->id])->save();

            return $payout;
        });
    }

    public function assertAccountActive(User $creator): void
    {
        if (app(AccountStatusService::class)->snapshot($creator->fresh() ?? $creator)['account_status'] !== User::ACCOUNT_ACTIVE) {
            throw ValidationException::withMessages(['payout' => ['Esta cuenta está suspendida o inhabilitada, así que no puede recibir retiros.']]);
        }
    }

    public function assertIdentityReady(User $creator, ?CreatorWallet $wallet): void
    {
        if (IdentityVerificationService::walletVerifiedFor($creator, $wallet)) {
            return;
        }

        $message = $wallet?->identity_verified_at
            ? 'Tu cuenta de cobro en Stripe cambió. Verifica tu identidad de nuevo antes de retirar.'
            : 'Verifica tu identidad (identificación oficial o pasaporte) antes de retirar.';

        throw ValidationException::withMessages(['payout' => [$message]]);
    }

    public function claimForProcessing(Payout $payout): ?Payout
    {
        return DB::transaction(function () use ($payout) {
            $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }

            if (in_array($locked->status, ['failed', 'requested'], true)) {
                $creator = User::find($locked->creator_id);
                if (! $creator) {
                    return null;
                }
                if ($locked->status === 'failed') {
                    $this->assertAccountActive($creator);
                }
                $this->assertIdentityReady($creator, CreatorWallet::where('user_id', $creator->id)->first());
            }

            if ($locked->status === 'failed') {
                $debit = $this->ledger->debitForPayout((int) $locked->creator_id, (int) $locked->coins_converted, (int) $locked->id);
                $locked->forceFill([
                    'status' => 'processing',
                    'attempt' => (int) $locked->attempt + 1,
                    'ledger_debit_id' => $debit->id,
                    'failure_reason' => null,
                ])->save();

                return $locked;
            }

            if (in_array($locked->status, ['requested', 'processing'], true)) {
                $locked->forceFill(['status' => 'processing'])->save();

                return $locked;
            }

            return null;
        });
    }

    public function markPaid(Payout $payout, string $transferId): Payout
    {
        return DB::transaction(function () use ($payout, $transferId) {
            $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked) {
                return $payout;
            }

            if ($locked->status === 'processing') {
                $locked->forceFill([
                    'status' => 'paid',
                    'stripe_transfer_id' => $transferId,
                    'processed_at' => now(),
                    'failure_reason' => null,
                ])->save();
            }

            return $locked;
        });
    }

    public function markFailed(Payout $payout, string $reason): Payout
    {
        return DB::transaction(function () use ($payout, $reason) {
            $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'processing') {
                return $locked ?? $payout;
            }

            $locked->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 500)])->save();
            $this->ledger->reversePayoutDebit(
                (int) $locked->creator_id,
                (int) $locked->coins_converted,
                (int) $locked->id,
                (int) ($locked->ledger_debit_id ?? 0),
                'failed',
            );

            return $locked;
        });
    }

    public function markUnconfirmed(Payout $payout, string $reason): Payout
    {
        return DB::transaction(function () use ($payout, $reason) {
            $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'processing') {
                return $locked ?? $payout;
            }

            $locked->forceFill(['failure_reason' => mb_substr(self::UNCONFIRMED_PREFIX.$reason, 0, 500)])->save();

            return $locked;
        });
    }

    public function markOnHold(Payout $payout, string $reason): Payout
    {
        return DB::transaction(function () use ($payout, $reason) {
            $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'processing') {
                return $locked ?? $payout;
            }

            $prefix = str_starts_with((string) $locked->failure_reason, self::UNCONFIRMED_PREFIX)
                ? self::UNCONFIRMED_PREFIX.self::ON_HOLD_PREFIX
                : self::ON_HOLD_PREFIX;
            $locked->forceFill(['failure_reason' => mb_substr($prefix.$reason, 0, 500)])->save();

            return $locked;
        });
    }

    public function markWaitingFunds(Payout $payout, string $reason, bool $newAttempt = false): Payout
    {
        $result = DB::transaction(function () use ($payout, $reason, $newAttempt) {
            $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'processing') {
                return $locked ?? $payout;
            }

            $prefix = str_starts_with((string) $locked->failure_reason, self::UNCONFIRMED_PREFIX)
                ? self::UNCONFIRMED_PREFIX.self::WAITING_FUNDS_PREFIX
                : self::WAITING_FUNDS_PREFIX;
            $changes = ['failure_reason' => mb_substr($prefix.$reason, 0, 500)];
            if ($newAttempt) {
                $changes['attempt'] = (int) $locked->attempt + 1;
            }
            $locked->forceFill($changes)->save();

            return $locked;
        });

        try {
            app(AlertCenter::class)->record(
                'payouts.waiting_funds',
                'high',
                'stripe',
                'Retiros de creadores esperando fondos',
                'El saldo disponible en Stripe no alcanza para enviar un retiro. El dinero del creador sigue apartado y se reintenta solo.',
                'Revisa Admin → Monetización → Dinero de creadores y activa un saldo mínimo en Stripe.',
                'payouts',
                ['payout_id' => $result->id],
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return $result;
    }

    public function reject(Payout $payout): Payout
    {
        return DB::transaction(function () use ($payout) {
            $locked = Payout::whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->status, ['requested', 'failed'], true)) {
                return $locked ?? $payout;
            }

            if ($locked->status === 'requested') {
                $this->ledger->reversePayoutDebit(
                    (int) $locked->creator_id,
                    (int) $locked->coins_converted,
                    (int) $locked->id,
                    (int) ($locked->ledger_debit_id ?? 0),
                    'rejected',
                );
            }

            $locked->forceFill(['status' => 'rejected'])->save();

            return $locked;
        });
    }
}
