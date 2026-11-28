<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Notifications\SubscriptionRenewalReminderNotification;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendSubscriptionRenewalReminders extends Command
{
    protected $signature = 'charbook:subscription-renewal-reminders';

    protected $description = 'Avisa por correo, con al menos 5 días de anticipación, de cada renovación automática de un plan.';

    private const PLAN_NAMES = ['premium' => 'Premium', 'premium_plus' => 'Premium Plus'];

    public function handle(): int
    {
        $sent = 0;

        $ids = Subscription::query()
            ->where('status', 'active')
            ->where('cancel_at_period_end', false)
            ->whereNotNull('stripe_subscription_id')
            ->whereIn('plan', array_keys(self::PLAN_NAMES))
            ->whereBetween('current_period_end', [now(), now()->addDays(7)])
            ->where(function ($query) {
                $query->whereNull('renewal_reminder_for')
                    ->orWhereColumn('renewal_reminder_for', '<', 'current_period_end');
            })
            ->pluck('id');

        foreach ($ids as $id) {
            $subscription = DB::transaction(function () use ($id) {
                $locked = Subscription::query()->lockForUpdate()->find($id);
                if (! $locked
                    || $locked->status !== 'active'
                    || $locked->cancel_at_period_end
                    || ! $locked->current_period_end
                    || ($locked->renewal_reminder_for && $locked->renewal_reminder_for->gte($locked->current_period_end))) {
                    return null;
                }

                $locked->forceFill(['renewal_reminder_for' => $locked->current_period_end])->save();

                return $locked;
            });

            if (! $subscription || ! $subscription->user || ! $subscription->user->email) {
                continue;
            }

            $price = app(StripeService::class)->upcomingRenewalAmount((string) $subscription->stripe_subscription_id)
                ?? (float) PlatformSettings::get($subscription->plan === 'premium_plus' ? 'subs.premium_plus_price_usd' : 'subs.premium_price_usd');

            try {
                $subscription->user->notify(new SubscriptionRenewalReminderNotification(
                    self::PLAN_NAMES[$subscription->plan],
                    $subscription->current_period_end,
                    $price,
                ));
                $sent++;
            } catch (\Throwable $e) {
                Subscription::query()->whereKey($subscription->id)->update(['renewal_reminder_for' => null]);
                Log::channel('payments')->warning('[billing] No se pudo enviar el aviso de renovación; se reintentará.', [
                    'subscription_id' => $subscription->id,
                    'error' => $e::class,
                ]);
            }
        }

        $this->info("Avisos de renovación enviados: {$sent}.");

        return self::SUCCESS;
    }
}
