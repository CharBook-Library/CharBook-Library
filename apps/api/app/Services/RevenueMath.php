<?php

namespace App\Services;

use App\Models\CoinPackage;
use App\Models\StripeCoinPurchase;
use Illuminate\Support\Facades\Cache;

class RevenueMath
{
    private const FALLBACK_MXN_PER_USD = 15.0;

    public static function netUsd(float $grossUsd, bool $subscription = false): float
    {
        if ($grossUsd <= 0) {
            return 0.0;
        }

        $vatPct = max(0.0, (float) PlatformSettings::get('fees.sales_vat_pct'));
        $cardPct = max(0.0, (float) PlatformSettings::get('fees.card_pct'));
        $billingPct = $subscription ? max(0.0, (float) PlatformSettings::get('fees.billing_pct')) : 0.0;
        $feeVatPct = max(0.0, (float) PlatformSettings::get('fees.fee_vat_pct'));
        $fixedUsd = max(0.0, (float) PlatformSettings::get('fees.card_fixed_mxn')) / self::mxnPerUsd();

        $fees = ($grossUsd * ($cardPct + $billingPct) / 100 + $fixedUsd) * (1 + $feeVatPct / 100);

        return max(0.0, $grossUsd / (1 + $vatPct / 100) - $fees);
    }

    public static function netUsdPerCoin(): float
    {
        return self::netUsdPerCoinWithSource()['value'];
    }

    public static function netUsdPerCoinWithSource(): array
    {
        $packages = array_column(self::packageRows(), 'net_usd_per_coin');
        $purchases = self::purchaseSnapshotValues();

        if ($packages === [] && $purchases === []) {
            $reference = (float) PlatformSettings::get('coins.premium_usd_per_coin');

            return [
                'value' => $reference > 0 ? self::netUsd($reference * 100) / 100 : 0.0,
                'source' => 'reference',
            ];
        }

        $packageFloor = $packages === [] ? null : min($packages);
        $purchaseFloor = $purchases === [] ? null : min($purchases);
        $value = min(array_filter([$packageFloor, $purchaseFloor], fn ($v) => $v !== null));

        return [
            'value' => max(0.0, $value),
            'source' => $packageFloor !== null && $packageFloor <= $value ? 'package' : 'purchase',
        ];
    }

    private static function purchaseSnapshotValues(): array
    {
        $snapshots = Cache::remember('revenue-math:purchase-snapshots', 300, fn () => StripeCoinPurchase::query()
            ->whereIn('status', [StripeCoinPurchase::STATUS_PENDING_CHARGE, StripeCoinPurchase::STATUS_CONFIRMED])
            ->where('total_coins', '>', 0)
            ->where('original_amount_cents', '>', 0)
            ->distinct()
            ->get(['original_amount_cents', 'total_coins'])
            ->map(fn (StripeCoinPurchase $purchase) => [(int) $purchase->original_amount_cents, (int) $purchase->total_coins])
            ->all());

        return array_map(
            fn (array $snapshot) => self::netUsd($snapshot[0] / 100) / $snapshot[1],
            $snapshots,
        );
    }

    public static function packageRows(): array
    {
        return CoinPackage::where('is_active', true)
            ->orderBy('sort')
            ->get(['id', 'name', 'coins', 'bonus_coins', 'price_usd'])
            ->map(function (CoinPackage $package) {
                $coins = (int) $package->coins + (int) $package->bonus_coins;
                $price = (float) $package->price_usd;
                if ($coins <= 0 || $price <= 0) {
                    return null;
                }

                $net = self::netUsd($price);

                return [
                    'id' => $package->id,
                    'name' => $package->name,
                    'coins' => $coins,
                    'price_usd' => $price,
                    'net_usd' => round($net, 4),
                    'net_usd_per_coin' => $net / $coins,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private static function mxnPerUsd(): float
    {
        $rate = (float) PlatformSettings::get('payouts.usd_exchange_rate');

        return $rate > 0 ? $rate : self::FALLBACK_MXN_PER_USD;
    }
}
