<?php

namespace App\Console\Commands;

use App\Models\CreatorFundDistribution;
use App\Models\CreatorFundReversal;
use App\Models\CreatorFundShare;
use App\Models\RevenueEvent;
use App\Models\SubscriptionRead;
use App\Models\User;
use App\Services\CreatorLedgerService;
use App\Services\PlatformSettings;
use App\Services\RevenueMath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RunCreatorFund extends Command
{
    protected $signature = 'charbook:creator-fund {month : YYYY-MM}';

    protected $description = 'Reparte el fondo de suscriptores del mes entre los creadores de las obras de pago que leyó cada suscriptor';

    private const REVERSAL_LOOKBACK_DAYS = 400;

    public function handle(CreatorLedgerService $ledger): int
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            $this->info('Operaciones financieras desactivadas; no se liquidó el fondo de creadores.');

            return self::SUCCESS;
        }

        $month = (string) $this->argument('month');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('Formato de mes inválido (usa YYYY-MM).');

            return self::FAILURE;
        }

        if ($month >= now()->format('Y-m')) {
            $this->error('Solo se reparte un mes que ya terminó.');

            return self::FAILURE;
        }

        $lock = Cache::lock("charbook:creator-fund:{$month}", 900);
        if (! $lock->get()) {
            $this->warn("El fondo de {$month} ya se está repartiendo.");

            return self::SUCCESS;
        }

        try {
            if (CreatorFundDistribution::where('month', $month)->where('status', 'credited')->exists()) {
                $this->warn("El fondo de {$month} ya fue acreditado.");

                return self::SUCCESS;
            }

            return $this->distribute($month, $ledger);
        } finally {
            $lock->release();
        }
    }

    private function distribute(string $month, CreatorLedgerService $ledger): int
    {
        $from = "{$month}-01 00:00:00";
        $to = date('Y-m-t 23:59:59', strtotime($from));
        $fundPct = min(90.0, max(0.0, (float) PlatformSettings::get('fund.subscription_pct')));
        $discountPct = min(100, max(0, (int) PlatformSettings::get('subs.premium_unlock_discount_pct')));
        $holdDays = max(7, (int) PlatformSettings::get('fund.hold_days'));
        $netPerCoin = RevenueMath::netUsdPerCoin();
        $coinMicro = CreatorLedgerService::coinMicroUsd();

        $contributions = [];
        RevenueEvent::whereIn('category', ['subscription_premium', 'subscription_plus'])
            ->whereBetween('created_at', [$from, $to])
            ->whereNotNull('user_id')
            ->where('gross_usd', '>', 0)
            ->orderBy('id')
            ->get(['user_id', 'gross_usd'])
            ->each(function (RevenueEvent $event) use (&$contributions, $fundPct) {
                $userId = (int) $event->user_id;
                $share = RevenueMath::netUsd((float) $event->gross_usd, true) * $fundPct / 100;
                $contributions[$userId] = ($contributions[$userId] ?? 0) + (int) floor($share * 1_000_000);
            });
        $poolMicro = array_sum($contributions);

        $reversals = $this->pendingReversals($from);

        $readsByUser = collect();
        foreach (array_chunk(array_keys($contributions), 1000) as $userIds) {
            $readsByUser = $readsByUser->concat(
                SubscriptionRead::where('period', $month)
                    ->whereIn('user_id', $userIds)
                    ->whereNotNull('creator_id')
                    ->where('weight_coins', '>', 0)
                    ->get(['user_id', 'creator_id', 'weight_coins'])
            );
        }
        $readsByUser = $readsByUser->groupBy('user_id');

        $creatorIds = $readsByUser->flatMap(fn ($rows) => $rows->pluck('creator_id'))->unique()->values();
        $levels = User::whereIn('id', $creatorIds)
            ->withCreatorLevelData()
            ->get()
            ->mapWithKeys(fn (User $creator) => [$creator->id => $creator->creator_level]);

        $summary = ['netted' => 0, 'clawed' => 0];
        $breakdown = [];
        $effectivePoolMicro = $poolMicro;

        DB::transaction(function () use (
            $month, $from, $reversals, $readsByUser, $levels, $netPerCoin, $discountPct, $holdDays, $coinMicro, $ledger,
            &$contributions, &$summary, &$breakdown, &$effectivePoolMicro, $poolMicro
        ) {
            foreach ($reversals as $reversal) {
                $this->applyReversal($reversal, $month, $from, $contributions, $coinMicro, $ledger, $summary);
            }
            $effectivePoolMicro = array_sum($contributions);

            $credits = [];
            $weights = [];
            $shares = [];
            foreach ($readsByUser as $userId => $rows) {
                $pool = (int) ($contributions[(int) $userId] ?? 0);
                $total = (int) $rows->sum('weight_coins');
                if ($pool <= 0 || $total <= 0) {
                    continue;
                }

                foreach ($rows->groupBy('creator_id') as $creatorId => $creatorRows) {
                    $creatorId = (int) $creatorId;
                    $weight = (int) $creatorRows->sum('weight_coins');
                    $sharePct = PlatformSettings::creatorSharePct($levels[$creatorId] ?? null);
                    $cap = (int) floor($weight * (100 - $discountPct) / 100 * $netPerCoin * $sharePct / 100 * 1_000_000);
                    $amount = min(intdiv($pool * $weight, $total), $cap);
                    if ($amount <= 0) {
                        continue;
                    }

                    $credits[$creatorId] = ($credits[$creatorId] ?? 0) + $amount;
                    $weights[$creatorId] = ($weights[$creatorId] ?? 0) + $weight;
                    $shares[] = ['subscriber_id' => (int) $userId, 'creator_id' => $creatorId, 'micro_usd' => $amount];
                }
            }

            ksort($credits);
            foreach ($credits as $creatorId => $micro) {
                $usd = $micro / 1_000_000;
                $event = RevenueEvent::create([
                    'category' => 'creator_fund',
                    'gross_usd' => 0,
                    'creator_usd' => round($usd, 2),
                    'platform_usd' => -round($usd, 2),
                    'creator_id' => $creatorId,
                    'meta' => ['month' => $month, 'weight_coins' => $weights[$creatorId]],
                ]);

                $tx = $ledger->creditPendingMicroUsd(
                    $creatorId,
                    $micro,
                    'creator_fund',
                    $event->id,
                    "fund:{$month}:{$creatorId}",
                    ['month' => $month],
                    $holdDays,
                );

                $breakdown[] = [
                    'creator_id' => $creatorId,
                    'weight_coins' => $weights[$creatorId],
                    'usd' => round($usd, 6),
                    'coins' => (int) ($tx?->amount ?? 0),
                ];
            }

            foreach ($shares as $share) {
                CreatorFundShare::forceCreate($share + ['month' => $month]);
            }

            CreatorFundDistribution::updateOrCreate(
                ['month' => $month],
                [
                    'pool_usd' => round($effectivePoolMicro / 1_000_000, 2),
                    'total_points' => array_sum($weights),
                    'status' => 'credited',
                    'breakdown' => [
                        'creators' => $breakdown,
                        'gross_pool_usd' => round($poolMicro / 1_000_000, 6),
                        'reversals' => [
                            'netted_usd' => round($summary['netted'] / 1_000_000, 6),
                            'clawed_usd' => round($summary['clawed'] / 1_000_000, 6),
                        ],
                    ],
                ],
            );
        });

        $this->info(sprintf(
            'Mes %s · fondo de suscriptores: %.2f USD · repartido: %.2f USD a %d creadores · reembolsos descontados del fondo: %.2f USD · recuperados de creadores: %.2f USD',
            $month,
            $effectivePoolMicro / 1_000_000,
            array_sum(array_column($breakdown, 'usd')),
            count($breakdown),
            $summary['netted'] / 1_000_000,
            $summary['clawed'] / 1_000_000,
        ));

        return self::SUCCESS;
    }

    private function pendingReversals(string $monthStart)
    {
        $applied = CreatorFundReversal::pluck('revenue_event_id')->flip();
        $firstShareMonth = CreatorFundShare::min('month');
        $cutoff = $firstShareMonth && "{$firstShareMonth}-01 00:00:00" < $monthStart
            ? "{$firstShareMonth}-01 00:00:00"
            : $monthStart;
        $lookback = now()->subDays(self::REVERSAL_LOOKBACK_DAYS)->toDateTimeString();

        return RevenueEvent::where('category', 'other')
            ->where('gross_usd', '<', 0)
            ->whereNotNull('user_id')
            ->where('created_at', '>=', max($cutoff, $lookback))
            ->where('created_at', '<=', now())
            ->orderBy('id')
            ->get(['id', 'user_id', 'gross_usd', 'meta', 'created_at'])
            ->filter(function (RevenueEvent $event) use ($applied) {
                $meta = (array) ($event->meta ?? []);

                return ! $applied->has($event->id)
                    && empty($meta['coin_purchase_id'])
                    && array_key_exists('purchased_coins', $meta)
                    && (int) $meta['purchased_coins'] === 0;
            })
            ->values();
    }

    private function applyReversal(RevenueEvent $reversal, string $month, string $monthStart, array &$contributions, int $coinMicro, CreatorLedgerService $ledger, array &$summary): void
    {
        $subscriberId = (int) $reversal->user_id;
        $fundPct = min(90.0, max(0.0, (float) PlatformSettings::get('fund.subscription_pct')));
        $reduction = (int) floor($this->reversedNetUsd($reversal) * $fundPct / 100 * 1_000_000);

        $canNet = $reversal->created_at !== null && $reversal->created_at->toDateTimeString() >= $monthStart;
        $netted = $canNet ? min($reduction, (int) ($contributions[$subscriberId] ?? 0)) : 0;
        if ($netted > 0) {
            $contributions[$subscriberId] -= $netted;
        }
        $remaining = $reduction - $netted;
        $clawed = 0;

        $latestMonth = $remaining > 0
            ? CreatorFundShare::where('subscriber_id', $subscriberId)->where('month', '<', $month)->max('month')
            : null;

        if ($latestMonth) {
            $shares = CreatorFundShare::where('subscriber_id', $subscriberId)
                ->where('month', $latestMonth)
                ->whereColumn('clawed_micro_usd', '<', 'micro_usd')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($shares as $share) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, (int) $share->micro_usd - (int) $share->clawed_micro_usd);
                $coins = intdiv($take, $coinMicro);
                if ($coins > 0) {
                    $ledger->clawback((int) $share->creator_id, $coins, [
                        'reason' => 'subscription_reversal',
                        'month' => $share->month,
                        'revenue_event_id' => $reversal->id,
                    ], "fund-clawback:{$reversal->id}:{$share->id}");
                }

                $share->forceFill(['clawed_micro_usd' => (int) $share->clawed_micro_usd + $take])->save();
                $remaining -= $take;
                $clawed += $coins * $coinMicro;
            }
        }

        CreatorFundReversal::forceCreate([
            'revenue_event_id' => $reversal->id,
            'month' => $month,
            'subscriber_id' => $subscriberId,
            'reduction_micro_usd' => $reduction,
            'netted_micro_usd' => $netted,
            'clawed_micro_usd' => $clawed,
            'unmatched_micro_usd' => max(0, $remaining),
        ]);

        $summary['netted'] += $netted;
        $summary['clawed'] += $clawed;
    }

    private function reversedNetUsd(RevenueEvent $reversal): float
    {
        $meta = (array) ($reversal->meta ?? []);
        $original = (int) ($meta['original_amount_cents'] ?? 0);
        $applied = (int) ($meta['applied_amount_cents'] ?? 0);
        $total = (int) ($meta['total_applied_cents'] ?? 0);

        if ($original > 0 && $applied > 0 && $total >= $applied && $total <= $original) {
            $before = RevenueMath::netUsd(($original - ($total - $applied)) / 100, true);
            $after = RevenueMath::netUsd(($original - $total) / 100, true);

            return max(0.0, $before - $after);
        }

        return RevenueMath::netUsd(abs((float) $reversal->gross_usd), true);
    }
}
