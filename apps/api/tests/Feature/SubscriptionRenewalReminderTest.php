<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SubscriptionRenewalReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SubscriptionRenewalReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.secret' => null]);
    }

    public function test_it_warns_once_per_period_at_least_five_days_before_renewal(): void
    {
        Notification::fake();
        $soon = $this->subscription(now()->addDays(6));
        $later = $this->subscription(now()->addDays(20));
        $cancelled = $this->subscription(now()->addDays(6), cancelAtPeriodEnd: true);
        $manual = $this->subscription(now()->addDays(6), stripeId: null);

        $this->artisan('charbook:subscription-renewal-reminders')->assertSuccessful();
        $this->artisan('charbook:subscription-renewal-reminders')->assertSuccessful();

        Notification::assertSentToTimes($soon->user, SubscriptionRenewalReminderNotification::class, 1);
        Notification::assertNotSentTo([$later->user, $cancelled->user, $manual->user], SubscriptionRenewalReminderNotification::class);

        $soon->forceFill(['current_period_end' => now()->addDays(36)])->save();
        $this->travel(30)->days();
        $this->artisan('charbook:subscription-renewal-reminders')->assertSuccessful();

        Notification::assertSentToTimes($soon->user, SubscriptionRenewalReminderNotification::class, 2);
    }

    public function test_the_email_states_plan_date_amount_and_how_to_cancel(): void
    {
        $user = User::factory()->create(['name' => 'Ana']);
        $mail = (new SubscriptionRenewalReminderNotification('Premium Plus', now()->addDays(6), 9.99))->toMail($user);
        $html = (string) $mail->render();

        $this->assertStringContainsString('Premium Plus', $html);
        $this->assertStringContainsString('US$9.99', $html);
        $this->assertStringContainsString('/ajustes/suscripciones', $html);
    }

    private function subscription($periodEnd, bool $cancelAtPeriodEnd = false, ?string $stripeId = 'sub_auto'): Subscription
    {
        $user = User::factory()->create();

        return Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'stripe_subscription_id' => $stripeId ? $stripeId.'_'.$user->id : null,
            'status' => 'active',
            'current_period_end' => $periodEnd,
            'cancel_at_period_end' => $cancelAtPeriodEnd,
        ]);
    }
}
