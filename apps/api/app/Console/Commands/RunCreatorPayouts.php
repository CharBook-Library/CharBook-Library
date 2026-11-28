<?php

namespace App\Console\Commands;

use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Models\User;
use App\Services\PayoutService;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class RunCreatorPayouts extends Command
{
    protected $signature = 'charbook:creator-payouts
                            {--auto : Envía los retiros automáticos aunque hoy no sea el día configurado}';

    protected $description = 'Confirma los retiros que Stripe no respondió y, el día configurado del mes, envía el retiro automático de cada creador verificado.';

    public function handle(PayoutService $payouts, StripeService $stripe): int
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            $this->info('Operaciones financieras desactivadas; no se enviaron ni procesaron retiros.');

            return self::SUCCESS;
        }

        $confirmed = 0;
        Payout::where('status', 'processing')
            ->where('updated_at', '<', now()->subMinutes(30))
            ->orderBy('id')
            ->get()
            ->each(function (Payout $payout) use ($stripe, &$confirmed) {
                $result = $stripe->processPayout($payout);
                if ($result->status !== 'processing') {
                    $confirmed++;
                }
            });

        $sent = 0;
        $autoDay = (int) PlatformSettings::get('payouts.auto_day');
        $isAutoDay = $this->option('auto') || now()->day === $autoDay;

        if ((bool) PlatformSettings::get('payouts.auto_enabled') && $isAutoDay && $payouts->settlement()['configured']) {
            CreatorWallet::where('payouts_enabled', true)
                ->whereNotNull('identity_verified_at')
                ->where('auto_payouts', true)
                ->where('available_coins', '>', 0)
                ->orderBy('user_id')
                ->pluck('user_id')
                ->each(function ($userId) use ($payouts, $stripe, &$sent) {
                    $creator = User::find($userId);
                    if (! $creator) {
                        return;
                    }

                    try {
                        $payout = $payouts->request($creator, 'auto');
                    } catch (ValidationException) {
                        return;
                    }

                    $claimed = $payouts->claimForProcessing($payout);
                    if ($claimed) {
                        $stripe->processPayout($claimed);
                    }
                    $sent++;
                });
        }

        $this->info("Retiros confirmados: {$confirmed}. Retiros automáticos enviados: {$sent}.");

        return self::SUCCESS;
    }
}
