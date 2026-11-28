<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\CreatorFundDistribution;
use App\Models\ManualEntitlement;
use App\Models\Notification;
use App\Models\RevenueEvent;
use App\Models\Review;
use App\Models\Subscription;
use App\Models\SubscriptionRead;
use App\Models\User;
use App\Notifications\MembershipGiftNotification;
use App\Services\Entitlements;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use App\Services\UnlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFake;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ManualEntitlementTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 11, 17, 12, 0, 0, 'UTC'));
        Config::set('scout.driver', null);

        foreach (['reader', 'creator', 'moderator', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super_admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_grant_gives_the_plan_records_the_audit_and_notifies_in_app_and_by_mail(): void
    {
        NotificationFake::fake();
        $target = User::factory()->create();

        $this->grant($target, 'premium_plus', 30, 'Premio de lectura')
            ->assertCreated()
            ->assertJsonPath('data.starts_at', now()->toIso8601String())
            ->assertJsonPath('data.ends_at', now()->addDays(30)->toIso8601String())
            ->assertJsonPath('data.granted_by.id', $this->superAdmin->id);

        $this->assertSame('premium_plus', $this->planOf($target));
        $this->assertTrue(Entitlements::can($target->fresh(), 'downloads'));

        $audit = DB::table('admin_audit_logs')->where('action', 'user.membership_gift_granted')->sole();
        $this->assertSame($this->superAdmin->id, (int) $audit->admin_id);
        $this->assertSame('user', $audit->entity_type);
        $this->assertSame($target->id, (int) $audit->entity_id);
        $this->assertSame('Premio de lectura', $audit->reason);
        $changes = json_decode($audit->changes, true);
        $this->assertNull($changes['before']);
        $this->assertSame('premium_plus', $changes['after']['plan']);
        $this->assertSame(now()->addDays(30)->toIso8601String(), $changes['after']['ends_at']);

        $notice = Notification::where('user_id', $target->id)->sole();
        $this->assertSame('membership_gift', $notice->type);
        $this->assertSame('/ajustes/suscripciones', $notice->link);
        $this->assertStringContainsString('Premium Plus', $notice->title);

        NotificationFake::assertSentTo(
            $target,
            MembershipGiftNotification::class,
            fn (MembershipGiftNotification $mail) => $mail->event === MembershipGiftNotification::GRANTED
                && $mail->plan === 'premium_plus'
                && $mail->endsAt->equalTo(now()->addDays(30)),
        );
    }

    public function test_every_allowed_duration_works_and_nothing_longer_is_accepted(): void
    {
        foreach (ManualEntitlement::DURATION_DAYS as $days) {
            $target = User::factory()->create();
            $this->grant($target, 'premium', $days)->assertCreated();
            $gift = ManualEntitlement::where('user_id', $target->id)->sole();
            $this->assertSame($days * 86400, $gift->ends_at->getTimestamp() - $gift->starts_at->getTimestamp());
        }

        $target = User::factory()->create();
        foreach ([1, 31, 181, 365, 3650] as $days) {
            $this->grant($target, 'premium', $days)->assertStatus(422)->assertJsonValidationErrors('days');
        }
        $this->assertSame(0, ManualEntitlement::where('user_id', $target->id)->count());
    }

    public function test_gift_expires_exactly_at_its_end_date(): void
    {
        $target = User::factory()->create();
        $gift = $this->gift($target, ['plan' => 'premium', 'ends_at' => now()->addDays(7)]);

        $this->assertSame('premium', $this->planOf($target));

        $this->travelTo($gift->ends_at->copy()->subSecond());
        $this->assertSame('premium', $this->planOf($target));

        $this->travelTo($gift->ends_at);
        $this->assertNull($this->planOf($target));
        $this->assertSame('free', Entitlements::plan($target->fresh()));

        $this->travelTo($gift->ends_at->copy()->addDay());
        $this->assertNull($this->planOf($target));
        $this->assertSame('expired', $gift->fresh()->status());
    }

    public function test_scheduled_revoked_and_unknown_gifts_grant_nothing(): void
    {
        $scheduled = User::factory()->create();
        $this->gift($scheduled, ['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(8)]);

        $revoked = User::factory()->create();
        $this->gift($revoked, [
            'revoked_at' => now(),
            'revoked_by' => $this->superAdmin->id,
            'revoke_reason' => 'Revocado',
        ]);

        $unknown = User::factory()->create();
        $this->gift($unknown, ['plan' => 'lifetime']);

        foreach ([$scheduled, $revoked, $unknown] as $user) {
            $this->assertNull($this->planOf($user));
            $this->assertSame('free', Entitlements::plan($user->fresh()));
        }

        $loaded = User::query()
            ->whereKey([$scheduled->id, $revoked->id, $unknown->id])
            ->withCreatorLevelData()
            ->get();
        foreach ($loaded as $user) {
            $this->assertNull(app(UnlockService::class)->activePlan($user));
        }
    }

    public function test_revocation_removes_access_immediately_and_is_audited(): void
    {
        NotificationFake::fake();
        $target = User::factory()->create();
        $giftId = $this->grant($target)->assertCreated()->json('data.id');

        $this->revoke($target, $giftId, 'Se otorgó por error')
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked')
            ->assertJsonPath('data.revoked_by.id', $this->superAdmin->id)
            ->assertJsonPath('plan', 'free');

        $this->assertNull($this->planOf($target));

        $gift = ManualEntitlement::findOrFail($giftId);
        $this->assertNotNull($gift->revoked_at);
        $this->assertSame($this->superAdmin->id, (int) $gift->revoked_by);
        $this->assertSame('Se otorgó por error', $gift->revoke_reason);

        $audit = DB::table('admin_audit_logs')->where('action', 'user.membership_gift_revoked')->sole();
        $this->assertSame('Se otorgó por error', $audit->reason);
        $changes = json_decode($audit->changes, true);
        $this->assertNull($changes['before']['revoked_at']);
        $this->assertNotNull($changes['after']['revoked_at']);

        $this->assertSame(1, Notification::where('user_id', $target->id)->where('type', 'membership_gift_revoked')->count());
        NotificationFake::assertSentTo(
            $target,
            MembershipGiftNotification::class,
            fn (MembershipGiftNotification $mail) => $mail->event === MembershipGiftNotification::REVOKED,
        );

        $this->revoke($target, $giftId)
            ->assertStatus(409)
            ->assertJsonPath('code', 'manual_entitlement_not_active');
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'user.membership_gift_revoked')->count());
    }

    public function test_expired_or_foreign_gifts_cannot_be_revoked(): void
    {
        $target = User::factory()->create();
        $other = User::factory()->create();

        $expired = $this->gift($target, ['starts_at' => now()->subDays(10), 'ends_at' => now()->subDay()]);
        $this->revoke($target, $expired->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'manual_entitlement_not_active');

        $foreign = $this->gift($other);
        $this->revoke($target, $foreign->id)->assertNotFound();
        $this->assertNull($foreign->fresh()->revoked_at);

        $this->revoke($target, 999999)->assertNotFound();
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'user.membership_gift_revoked')->count());
    }

    public function test_only_one_gift_at_a_time_and_never_to_yourself(): void
    {
        $target = User::factory()->create();
        $first = $this->grant($target, 'premium', 7)->assertCreated()->json('data.id');

        $this->grant($target, 'premium_plus', 30)
            ->assertStatus(409)
            ->assertJsonPath('code', 'manual_entitlement_already_active');
        $this->assertSame(1, ManualEntitlement::where('user_id', $target->id)->count());

        $this->revoke($target, $first)->assertOk();
        $this->grant($target, 'premium_plus', 30)->assertCreated();
        $this->assertSame('premium_plus', $this->planOf($target));

        $this->travel(31)->days();
        $this->grant($target, 'premium', 7)->assertCreated();
        $this->assertSame(3, ManualEntitlement::where('user_id', $target->id)->count());

        $this->grant($this->superAdmin)->assertStatus(422)->assertJsonValidationErrors('user');
        $this->assertSame(0, ManualEntitlement::where('user_id', $this->superAdmin->id)->count());
    }

    public function test_highest_plan_wins_and_the_paid_plan_stays_separate(): void
    {
        $unlocks = app(UnlockService::class);

        $paidPremiumGiftPlus = User::factory()->create();
        $this->subscribe($paidPremiumGiftPlus, 'premium');
        $this->gift($paidPremiumGiftPlus, ['plan' => 'premium_plus']);

        $paidPlusGiftPremium = User::factory()->create();
        $this->subscribe($paidPlusGiftPremium, 'premium_plus');
        $this->gift($paidPlusGiftPremium, ['plan' => 'premium']);

        $giftOnly = User::factory()->create();
        $this->gift($giftOnly, ['plan' => 'premium']);

        $this->assertSame('premium_plus', $unlocks->activePlan($paidPremiumGiftPlus->fresh()));
        $this->assertSame('premium', $unlocks->paidPlan($paidPremiumGiftPlus->fresh()));
        $this->assertSame('premium_plus', $unlocks->giftedPlan($paidPremiumGiftPlus->fresh()));
        $this->assertSame('premium_plus', $unlocks->activePlan($paidPlusGiftPremium->fresh()));
        $this->assertSame('premium_plus', $unlocks->paidPlan($paidPlusGiftPremium->fresh()));
        $this->assertSame('premium', $unlocks->activePlan($giftOnly->fresh()));
        $this->assertNull($unlocks->paidPlan($giftOnly->fresh()));

        $loaded = User::query()
            ->whereKey([$paidPremiumGiftPlus->id, $paidPlusGiftPremium->id, $giftOnly->id])
            ->withCreatorLevelData()
            ->get()
            ->keyBy('id');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame('premium_plus', $unlocks->activePlan($loaded[$paidPremiumGiftPlus->id]));
        $this->assertSame('premium', $unlocks->paidPlan($loaded[$paidPremiumGiftPlus->id]));
        $this->assertSame('premium_plus', $unlocks->activePlan($loaded[$paidPlusGiftPremium->id]));
        $this->assertSame('premium', $unlocks->activePlan($loaded[$giftOnly->id]));
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        $this->travel(31)->days();
        $this->assertNull($unlocks->giftedPlan($loaded[$giftOnly->id]));
    }

    public function test_gift_only_reads_never_reach_the_creator_fund(): void
    {
        [$reader, , $book, $chapter] = $this->paidChapterFixture(['coin_price' => 15]);
        $this->gift($reader, ['plan' => 'premium_plus']);

        Sanctum::actingAs($reader);
        $this->getJson("/api/books/{$book->slug}/chapters/{$chapter->number}")->assertOk();
        $this->getJson("/api/books/{$book->slug}/chapters/{$chapter->number}")->assertOk();

        app(UnlockService::class)->recordSubscriptionRead($reader->fresh(), $book, null, 300);
        $this->assertSame(0, SubscriptionRead::count());

        $month = now()->format('Y-m');
        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addDay());
        $this->artisan('charbook:creator-fund', ['month' => $month])->assertSuccessful();

        $this->assertSame(0, RevenueEvent::where('category', 'creator_fund')->count());
        $this->assertEquals(0, (float) CreatorFundDistribution::where('month', $month)->value('pool_usd'));
    }

    public function test_mixed_plans_only_count_what_the_paid_plan_covers(): void
    {
        [$reader, $creator, $book, $chapter] = $this->paidChapterFixture(['coin_price' => 15]);
        $early = Chapter::create([
            'book_id' => $book->id,
            'number' => 2,
            'title' => 'Capítulo anticipado',
            'body' => 'Body',
            'position' => 2,
            'is_published' => true,
            'coin_price' => 20,
            'early_access_until' => now()->addDays(3),
        ]);
        $this->subscribe($reader, 'premium');
        $this->gift($reader, ['plan' => 'premium_plus']);

        Sanctum::actingAs($reader);
        $this->getJson("/api/books/{$book->slug}/chapters/{$early->number}")->assertOk();
        $this->assertSame(0, SubscriptionRead::count());

        $this->getJson("/api/books/{$book->slug}/chapters/{$chapter->number}")->assertOk();
        $read = SubscriptionRead::sole();
        $this->assertSame($chapter->id, (int) $read->chapter_id);
        $this->assertSame($creator->id, (int) $read->creator_id);
        $this->assertSame('premium', $read->plan);

        $plusSubscriber = User::factory()->create();
        $this->subscribe($plusSubscriber, 'premium_plus');
        Sanctum::actingAs($plusSubscriber);
        $this->getJson("/api/books/{$book->slug}/chapters/{$early->number}")->assertOk();
        $this->assertSame('premium_plus', SubscriptionRead::where('user_id', $plusSubscriber->id)->sole()->plan);
    }

    public function test_a_gift_never_blocks_buying_a_real_subscription(): void
    {
        $user = User::factory()->create();
        $this->gift($user, ['plan' => 'premium_plus']);

        $this->mock(StripeService::class, function ($mock) {
            $mock->shouldReceive('upgradeSubscriptionPlan')->never();
            $mock->shouldReceive('checkoutSubscription')->twice()->andReturn('https://checkout.stripe.test/session');
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertOk()
            ->assertJsonPath('url', 'https://checkout.stripe.test/session');
        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertOk()
            ->assertJsonPath('url', 'https://checkout.stripe.test/session');
    }

    public function test_checkout_decides_with_the_paid_plan_even_with_a_higher_gift(): void
    {
        $user = User::factory()->create();
        $row = $this->subscribe($user, 'premium');
        $this->gift($user, ['plan' => 'premium_plus']);

        $this->mock(StripeService::class, function ($mock) use ($row) {
            $mock->shouldReceive('checkoutSubscription')->never();
            $mock->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(
                    Mockery::type(User::class),
                    Mockery::on(fn ($subscription) => $subscription instanceof Subscription && $subscription->id === $row->id),
                    'premium_plus',
                )
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertOk()
            ->assertJsonPath('upgraded', true);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertStatus(422);
    }

    public function test_admin_list_shows_the_real_plan_and_current_gift_without_extra_queries_per_row(): void
    {
        $giftUser = User::factory()->create(['subscription_tier' => 'free']);
        $gift = $this->gift($giftUser, ['plan' => 'premium']);
        $staleTier = User::factory()->create(['subscription_tier' => 'premium_plus']);

        Sanctum::actingAs($this->superAdmin);
        $rows = collect($this->getJson('/api/admin/users')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('premium', $rows[$giftUser->id]['plan']);
        $this->assertSame('free', $rows[$giftUser->id]['subscription_tier']);
        $this->assertSame($gift->id, $rows[$giftUser->id]['membership_gift']['id']);
        $this->assertSame($gift->ends_at->toIso8601String(), $rows[$giftUser->id]['membership_gift']['ends_at']);
        $this->assertSame('free', $rows[$staleTier->id]['plan']);
        $this->assertNull($rows[$staleTier->id]['membership_gift']);

        $before = $this->queriesFor(fn () => $this->getJson('/api/admin/users')->assertOk());

        foreach (range(1, 10) as $i) {
            $user = User::factory()->create();
            $this->gift($user, ['plan' => $i % 2 ? 'premium' : 'premium_plus']);
            $this->subscribe($user, 'premium');
        }

        $after = $this->queriesFor(fn () => $this->getJson('/api/admin/users')->assertOk());
        $this->assertSame($before, $after);
    }

    public function test_batched_listings_honor_gifts_and_stay_fail_closed(): void
    {
        $author = Author::create(['name' => 'Autor QA', 'slug' => 'autor-qa']);
        $book = Book::create([
            'title' => 'Obra medida',
            'slug' => 'obra-medida',
            'description' => 'x',
            'author_id' => $author->id,
            'file_type' => 'epub',
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'is_hidden' => false,
        ]);

        $gifted = User::factory()->create();
        $this->gift($gifted, ['plan' => 'premium_plus']);
        $revoked = User::factory()->create();
        $this->gift($revoked, [
            'revoked_at' => now(),
            'revoked_by' => $this->superAdmin->id,
            'revoke_reason' => 'Revocado',
        ]);

        foreach ([$gifted, $revoked] as $i => $user) {
            Review::create(['user_id' => $user->id, 'book_id' => $book->id, 'rating' => 5, 'body' => "reseña {$i}"]);
        }

        $flags = collect($this->getJson("/api/books/{$book->slug}/reviews")->assertOk()->json('data'))
            ->mapWithKeys(fn ($row) => [$row['user']['id'] => $row['user']['is_premium_plus'] ?? null]);

        $this->assertTrue($flags[$gifted->id]);
        $this->assertFalse($flags[$revoked->id]);
    }

    public function test_history_lists_every_gift_with_status_and_actors(): void
    {
        $target = User::factory()->create();
        $otherAdmin = User::factory()->create();
        $otherAdmin->assignRole('super_admin');

        $expired = $this->gift($target, [
            'plan' => 'premium',
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDays(10),
            'reason' => 'Regalo antiguo',
        ]);
        $revoked = $this->gift($target, [
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->addDays(25),
            'granted_by' => $otherAdmin->id,
            'revoked_at' => now()->subDay(),
            'revoked_by' => $otherAdmin->id,
            'revoke_reason' => 'Error de captura',
        ]);
        $active = $this->gift($target, ['plan' => 'premium', 'reason' => 'Regalo vigente']);

        Sanctum::actingAs($this->superAdmin);
        $response = $this->getJson("/api/admin/users/{$target->id}/membership-gifts")
            ->assertOk()
            ->assertJsonPath('meta.plan', 'premium')
            ->assertJsonPath('meta.paid_plan', 'free')
            ->assertJsonPath('meta.gifted_plan', 'premium')
            ->assertJsonPath('meta.duration_days', ManualEntitlement::DURATION_DAYS);

        $this->assertSame([$active->id, $revoked->id, $expired->id], $response->json('data.*.id'));
        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame('active', $rows[$active->id]['status']);
        $this->assertSame('Regalo vigente', $rows[$active->id]['reason']);
        $this->assertSame($this->superAdmin->name, $rows[$active->id]['granted_by']['name']);
        $this->assertSame('revoked', $rows[$revoked->id]['status']);
        $this->assertSame($otherAdmin->name, $rows[$revoked->id]['revoked_by']['name']);
        $this->assertSame('Error de captura', $rows[$revoked->id]['revoke_reason']);
        $this->assertSame('expired', $rows[$expired->id]['status']);
    }

    public function test_member_sees_the_gift_without_internal_details(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $gift = $this->gift($user, ['plan' => 'premium_plus', 'reason' => 'Nota interna confidencial']);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/me/billing/subscription')
            ->assertOk()
            ->assertJsonPath('data.tier', 'free')
            ->assertJsonPath('data.plan', 'premium_plus')
            ->assertJsonPath('data.paid_plan', 'free')
            ->assertJsonPath('data.gift.plan', 'premium_plus')
            ->assertJsonPath('data.gift.ends_at', $gift->ends_at->toIso8601String());

        $this->assertStringNotContainsString('Nota interna confidencial', $response->getContent());

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('plan', 'premium_plus')
            ->assertJsonPath('is_premium_plus', true)
            ->assertJsonPath('subscription_tier', 'free');
    }

    public function test_gift_emails_render_with_plan_and_end_date(): void
    {
        $user = User::factory()->create(['name' => 'Lectora QA']);
        $endsAt = Carbon::create(2026, 12, 17, 12, 0, 0, 'UTC');

        $granted = (new MembershipGiftNotification(MembershipGiftNotification::GRANTED, 'premium_plus', $endsAt))->toMail($user);
        $this->assertSame('Te regalamos Premium Plus — CharBook Library', $granted->subject);
        $html = (string) $granted->render();
        $this->assertStringContainsString('Premium Plus', $html);
        $this->assertStringContainsString('17 de diciembre de 2026', $html);
        $this->assertStringContainsString('Lectora QA', $html);

        $revoked = (new MembershipGiftNotification(MembershipGiftNotification::REVOKED, 'premium', $endsAt))->toMail($user);
        $this->assertSame('Tu regalo de Premium terminó — CharBook Library', $revoked->subject);
        $this->assertStringContainsString('Tu regalo de Premium terminó', (string) $revoked->render());
    }

    private function grant(User $target, string $plan = 'premium_plus', int $days = 30, string $reason = 'Premio de lectura')
    {
        Sanctum::actingAs($this->superAdmin);

        return $this->postJson("/api/admin/users/{$target->id}/membership-gifts", [
            'plan' => $plan,
            'days' => $days,
            'reason' => $reason,
        ]);
    }

    private function revoke(User $target, int $giftId, string $reason = 'Se otorgó por error')
    {
        Sanctum::actingAs($this->superAdmin);

        return $this->postJson("/api/admin/users/{$target->id}/membership-gifts/{$giftId}/revoke", [
            'reason' => $reason,
        ]);
    }

    private function planOf(User $user): ?string
    {
        return app(UnlockService::class)->activePlan($user->fresh());
    }

    private function gift(User $user, array $overrides = []): ManualEntitlement
    {
        return ManualEntitlement::forceCreate(array_merge([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'reason' => 'Regalo de prueba',
            'granted_by' => $this->superAdmin->id,
        ], $overrides));
    }

    private function subscribe(User $user, string $plan): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
            'stripe_subscription_id' => 'sub_'.bin2hex(random_bytes(6)),
        ]);
    }

    private function queriesFor(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function paidChapterFixture(array $chapterOverrides = []): array
    {
        $reader = User::factory()->create();
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $author = Author::create(['name' => 'QA Author']);

        $book = Book::create([
            'title' => 'QA Gift Book',
            'description' => 'Fixture book for gift tests.',
            'author_id' => $author->id,
            'creator_id' => $creator->id,
            'access_type' => 'premium',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
            'monetization' => [
                'free_chapters' => 0,
                'packs' => [3, 5, 10],
                'pack_discount_pct' => ['3' => 5],
            ],
        ]);

        $chapter = Chapter::create(array_merge([
            'book_id' => $book->id,
            'number' => 1,
            'title' => 'QA Chapter',
            'body' => 'Body',
            'position' => 1,
            'is_published' => true,
            'coin_price' => 10,
            'early_access_until' => null,
        ], $chapterOverrides));

        return [$reader, $creator, $book->fresh(), $chapter->fresh()];
    }
}
