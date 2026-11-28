<?php

namespace Tests\Feature;

use App\Models\AdminAlert;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookPurchase;
use App\Models\Chapter;
use App\Models\CreatorCoinTransaction;
use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Models\RevenueEvent;
use App\Models\Subscription;
use App\Models\SubscriptionRead;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CreatorLedgerService;
use App\Services\Downloads\DownloadRejected;
use App\Services\Downloads\WorkDownloads;
use App\Services\PayoutService;
use App\Services\PlatformSettings;
use App\Services\UnlockService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class PaidWorksAndPayoutsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('scout.driver', null);
        Config::set('services.stripe.secret', 'sk_test_paid_works');
        Config::set('services.stripe.webhook_secret', null);
        Config::set('app.frontend_url', 'https://charbook.test');

        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }
        PlatformSettings::set('payouts.usd_exchange_rate', 17.5);

        foreach (['reader', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    public function test_the_creator_sets_one_price_for_a_complete_book(): void
    {
        [$creator, $book] = $this->completeBook(0);
        Sanctum::actingAs($creator);

        $this->patchJson("/api/me/works/{$book->id}/monetization", ['work_coin_price' => 300])
            ->assertOk()
            ->assertJsonPath('work_coin_price', 300);

        $this->assertSame(300, $book->fresh()->work_coin_price);
        $this->assertTrue($book->fresh()->isPaidWork());

        $this->patchJson("/api/me/works/{$book->id}/monetization", ['work_coin_price' => 0])->assertOk();
        $this->assertFalse($book->fresh()->isPaidWork());
    }

    public function test_complete_book_prices_respect_the_platform_limits(): void
    {
        [$creator, $book] = $this->completeBook(0);
        Sanctum::actingAs($creator);

        $this->patchJson("/api/me/works/{$book->id}/monetization", ['work_coin_price' => 30])
            ->assertStatus(422)->assertJsonValidationErrors('work_coin_price');
        $this->patchJson("/api/me/works/{$book->id}/monetization", ['work_coin_price' => 5000])
            ->assertStatus(422)->assertJsonValidationErrors('work_coin_price');

        $chapter = $this->chapter($book, 1, 0);
        $this->patchJson("/api/me/works/{$book->id}/monetization", [
            'chapters' => [['id' => $chapter->id, 'coin_price' => 10]],
        ])->assertStatus(422)->assertJsonValidationErrors('chapters');

        $series = $this->seriesBook($creator);
        $this->patchJson("/api/me/works/{$series->id}/monetization", ['work_coin_price' => 300])
            ->assertStatus(422)->assertJsonValidationErrors('work_coin_price');

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/me/works/{$book->id}/monetization", ['work_coin_price' => 300])->assertForbidden();

        $this->assertSame(0, $book->fresh()->work_coin_price);
    }

    public function test_the_creator_can_turn_off_the_free_wait(): void
    {
        [$creator] = $this->completeBook(0);
        $series = $this->seriesBook($creator);
        $chapter = $this->chapter($series, 1, 10);
        Sanctum::actingAs($creator);

        $this->patchJson("/api/me/works/{$series->id}/monetization", [
            'wait_unlock_enabled' => false,
            'wait_unlock_hours' => 72,
        ])->assertOk();

        $series->refresh();
        $this->assertFalse(app(UnlockService::class)->waitConfig($series)['enabled']);
        $this->assertSame(72, app(UnlockService::class)->waitConfig($series)['hours']);

        $access = app(UnlockService::class)->chapterAccess(User::factory()->create(), $series, $chapter);
        $this->assertFalse($access['access']);
        $this->assertFalse($access['wait_available']);

        $this->patchJson("/api/me/works/{$series->id}/monetization", ['wait_unlock_hours' => 12])
            ->assertStatus(422)->assertJsonValidationErrors('wait_unlock_hours');
    }

    public function test_buying_a_complete_book_pays_seventy_percent_to_the_creator(): void
    {
        [$creator, $book] = $this->completeBook(300);
        $reader = $this->readerWithCoins(1000);
        Sanctum::actingAs($reader);

        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-novel-1', 'expected_total' => 300])
            ->assertCreated()
            ->assertJsonPath('paid.premium', 300)
            ->assertJsonPath('creator_share.share_pct', 70)
            ->assertJsonPath('work.reason', 'purchased');

        $this->assertSame(700, Wallet::firstWhere('user_id', $reader->id)->premium_balance);
        $this->assertSame(1, BookPurchase::where('user_id', $reader->id)->where('book_id', $book->id)->count());

        $creatorWallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertSame(122, $creatorWallet->pending_coins);
        $this->assertSame(7531, $creatorWallet->earnings_carry_micro);

        $tx = CreatorCoinTransaction::firstWhere('creator_id', $creator->id);
        $this->assertSame('work_purchase', $tx->source);
        $this->assertSame($reader->id, (int) $tx->meta['reader_id']);

        $event = RevenueEvent::firstWhere('creator_id', $creator->id);
        $this->assertSame('2.97', (string) $event->gross_usd);
        $this->assertSame('1.74', (string) $event->platform_usd);
        $this->assertSame('1.23', (string) $event->creator_usd);
        $this->assertSame('work_purchase', $event->meta['kind']);

        $this->assertTrue(app(UnlockService::class)->canAccessFullBookFile($reader, $book->fresh()));
    }

    public function test_a_book_is_bought_once_and_only_by_readers(): void
    {
        [$creator, $book] = $this->completeBook(300);
        $reader = $this->readerWithCoins(1000);
        Sanctum::actingAs($reader);

        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-a', 'expected_total' => 300])->assertCreated();
        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-b', 'expected_total' => 300])
            ->assertOk()
            ->assertJsonPath('message', 'Ya compraste esta obra.');
        $this->assertSame(700, Wallet::firstWhere('user_id', $reader->id)->premium_balance);

        $poor = $this->readerWithCoins(100);
        Sanctum::actingAs($poor);
        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-poor', 'expected_total' => 300])->assertStatus(422);
        $this->assertSame(0, BookPurchase::where('user_id', $poor->id)->count());
        $this->assertSame(100, Wallet::firstWhere('user_id', $poor->id)->premium_balance);

        Sanctum::actingAs($creator);
        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-own', 'expected_total' => 300])->assertStatus(422);

        [, $free] = $this->completeBook(0);
        Sanctum::actingAs($reader);
        $this->postJson("/api/books/{$free->slug}/purchase", ['idempotency_key' => 'buy-free', 'expected_total' => 0])->assertStatus(422);

        [, $hidden] = $this->completeBook(300, ['is_hidden' => true]);
        $this->postJson("/api/books/{$hidden->slug}/purchase", ['idempotency_key' => 'buy-hidden', 'expected_total' => 300])->assertNotFound();

        $this->postJson("/api/books/{$book->slug}/purchase", [])->assertStatus(422);
    }

    public function test_reward_coins_cover_at_most_half_and_do_not_pay_the_creator(): void
    {
        [$creator, $book] = $this->completeBook(300);
        $reader = $this->readerWithCoins(1000);
        app(WalletService::class)->move($reader->id, 'reward', 500, 'admin_adjust', 'reward-seed-'.$reader->id);
        Sanctum::actingAs($reader);

        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-mix', 'use_reward' => 400, 'expected_total' => 300])
            ->assertCreated()
            ->assertJsonPath('paid.reward', 150)
            ->assertJsonPath('paid.premium', 150);

        $this->assertSame(61, CreatorWallet::firstWhere('user_id', $creator->id)->pending_coins);
    }

    public function test_subscribers_read_paid_books_but_pay_with_discount_to_own_them(): void
    {
        [, $book] = $this->completeBook(300);
        $subscriber = $this->readerWithCoins(1000);
        Subscription::create([
            'user_id' => $subscriber->id,
            'plan' => 'premium',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        $access = app(UnlockService::class)->workAccess($subscriber, $book);
        $this->assertTrue($access['access']);
        $this->assertSame('subscription', $access['reason']);

        Sanctum::actingAs($subscriber);
        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-sub', 'expected_total' => 270])
            ->assertCreated()
            ->assertJsonPath('pricing.discount_pct', 10)
            ->assertJsonPath('paid.total', 270);
    }

    public function test_the_file_of_a_paid_book_is_never_public(): void
    {
        Storage::fake('public');
        Storage::fake('r2_books');
        [, $book] = $this->completeBook(300);
        Storage::disk('public')->put($book->file_path, 'epub-bytes');

        $unlocks = app(UnlockService::class);
        $this->assertFalse($unlocks->isBookFileTrulyPublic($book));

        $this->getJson("/api/books/{$book->slug}")
            ->assertOk()
            ->assertJsonPath('data.is_paid', true)
            ->assertJsonPath('data.work_coin_price', 300)
            ->assertJsonPath('data.file_link', null);

        $this->assertContains($this->get("/api/books/{$book->slug}/file-proxy")->status(), [403, 404]);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();

        $buyer = $this->readerWithCoins(1000);
        Sanctum::actingAs($buyer);
        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-file', 'expected_total' => 300])->assertCreated();
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->assertStringContainsString('/file-proxy-private', $url);
        $this->assertStringContainsString('u='.$buyer->id, $url);
    }

    public function test_chapters_of_a_paid_book_open_with_the_purchase(): void
    {
        [, $book] = $this->completeBook(300, ['monetization' => ['free_chapters' => 1]]);
        $preview = $this->chapter($book, 1, 0);
        $locked = $this->chapter($book, 2, 0);
        $reader = $this->readerWithCoins(1000);
        $unlocks = app(UnlockService::class);

        $this->assertSame('free', $unlocks->chapterAccess($reader, $book, $preview)['reason']);
        $before = $unlocks->chapterAccess($reader, $book, $locked);
        $this->assertFalse($before['access']);
        $this->assertSame('work_purchase', $before['reason']);
        $this->assertFalse($before['wait_available']);

        Sanctum::actingAs($reader);
        $this->postJson("/api/chapters/{$locked->id}/unlock", ['idempotency_key' => 'chapter-of-paid-book'])->assertStatus(422);
        $this->postJson("/api/chapters/{$locked->id}/wait-unlock")->assertStatus(422);

        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-chapters', 'expected_total' => 300])->assertCreated();
        $unlocks->resetAccessCache();
        $this->assertSame('purchased', $unlocks->chapterAccess($reader, $book->fresh(), $locked)['reason']);

        $map = $this->getJson("/api/books/{$book->slug}/access")->assertOk();
        $map->assertJsonPath('work.purchased', true)->assertJsonPath('work.price', 300);
    }

    public function test_subscribers_cannot_download_a_paid_book_they_did_not_buy(): void
    {
        Storage::fake('public');
        Storage::fake('r2_books');
        [, $book] = $this->completeBook(300, ['allow_download' => true]);
        Storage::disk('public')->put($book->file_path, 'epub-bytes');

        $plus = User::factory()->create();
        Subscription::create([
            'user_id' => $plus->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        try {
            app(WorkDownloads::class)->eligibleSource($plus, $book, 'epub');
            $this->fail('Un suscriptor no debe descargar una obra de pago que no compró.');
        } catch (DownloadRejected $e) {
            $this->assertSame('nothing_to_download', $e->reason);
        }

        app(WalletService::class)->move($plus->id, 'premium', 1000, 'purchase', 'seed-plus');
        app(UnlockService::class)->purchaseWork($plus, $book, 0, 'buy-plus');

        $source = app(WorkDownloads::class)->eligibleSource($plus, $book->fresh(), 'epub');
        $this->assertSame('file', $source['kind']);
    }

    public function test_a_refund_claws_back_complete_book_earnings(): void
    {
        [$creator, $book] = $this->completeBook(300);
        $reader = $this->readerWithCoins(1000);
        app(UnlockService::class)->purchaseWork($reader, $book, 0, 'buy-refund');

        $result = app(CreatorLedgerService::class)->clawbackBuyerUnlockEarnings($reader->id, 999, 999, 're_qa_refund');

        $this->assertSame(122, $result[0]['clawed']);
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->pending_coins);
    }

    public function test_fractions_of_a_cent_are_carried_instead_of_lost(): void
    {
        [$creator] = $this->completeBook(0);
        $series = $this->seriesBook($creator);
        $reader = $this->readerWithCoins(1000);
        $unlocks = app(UnlockService::class);

        for ($n = 1; $n <= 10; $n++) {
            $chapter = $this->chapter($series, $n, 10);
            $unlocks->unlock($reader, $series, collect([$chapter]), 'single', null, 0, "carry-{$n}");
        }

        $wallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertSame(40, $wallet->pending_coins);
        $this->assertSame(9170, $wallet->earnings_carry_micro);
        $this->assertSame(40, (int) CreatorCoinTransaction::where('creator_id', $creator->id)->sum('amount'));
    }

    public function test_the_paid_filter_lists_only_paid_works(): void
    {
        [$creator, $paidBook] = $this->completeBook(300, ['title' => 'Faro de pago']);
        [, $freeBook] = $this->completeBook(0, ['title' => 'Faro gratis']);
        $paidSeries = $this->seriesBook($creator, 'Faro por capitulos');
        $this->chapter($paidSeries, 1, 0);
        $this->chapter($paidSeries, 2, 15);
        $draftSeries = $this->seriesBook($creator, 'Faro borrador');
        $this->chapter($draftSeries, 1, 15, false);

        $slugs = collect($this->getJson('/api/books?access_type=paid')->assertOk()->json('data'))->pluck('slug');
        $this->assertEqualsCanonicalizing([$paidBook->slug, $paidSeries->slug], $slugs->all());
        $this->assertNotContains($freeBook->slug, $slugs);

        $searched = collect($this->getJson('/api/books?access_type=paid&search=Faro')->assertOk()->json('data'))->pluck('slug');
        $this->assertEqualsCanonicalizing([$paidBook->slug, $paidSeries->slug], $searched->all());
    }

    public function test_a_payout_debits_once_and_pays_in_mexican_pesos(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_1', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.currency', 'mxn')
            ->assertJsonPath('data.amount_local', '525.00');

        $payout = Payout::firstWhere('creator_id', $creator->id);
        $create = $stripe->call('post /v1/transfers');
        $this->assertSame(52500, (int) $create['params']['amount']);
        $this->assertSame('mxn', $create['params']['currency']);
        $this->assertSame('acct_qa_creator', $create['params']['destination']);
        $this->assertSame("charbook-payout-{$payout->id}", $create['params']['transfer_group']);
        $this->assertContains("Idempotency-Key: charbook-payout-{$payout->id}-a1", $create['headers']);

        $this->assertSame('tr_qa_1', $payout->stripe_transfer_id);
        $this->assertLedgerMatchesWallet($creator->id);
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);

        $this->postJson('/api/me/creator/payouts')->assertStatus(422);
        $this->assertSame(1, Payout::where('creator_id', $creator->id)->count());
    }

    public function test_payouts_stay_closed_until_they_are_safe(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        Sanctum::actingAs($creator);

        PlatformSettings::set('payouts.usd_exchange_rate', null);
        $this->postJson('/api/me/creator/payouts')->assertStatus(422);

        PlatformSettings::set('payouts.usd_exchange_rate', 17.5);
        CreatorWallet::where('user_id', $creator->id)->update(['payouts_enabled' => false]);
        $this->postJson('/api/me/creator/payouts')->assertStatus(422);

        CreatorWallet::where('user_id', $creator->id)->update(['payouts_enabled' => true, 'available_coins' => 1000]);
        $this->postJson('/api/me/creator/payouts')->assertStatus(422);

        $this->assertSame(0, Payout::count());
        $this->assertSame(0, CreatorCoinTransaction::where('source', 'payout')->count());
    }

    public function test_a_rejected_transfer_returns_the_money_with_a_ledger_entry(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'account_invalid', 'message' => 'La cuenta de destino no es válida.']]],
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'failed');

        $this->assertSame(3000, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertSame(1, CreatorCoinTransaction::where('creator_id', $creator->id)->where('source', 'payout_reversal')->count());
        $this->assertLedgerMatchesWallet($creator->id);

        $payout = Payout::firstWhere('creator_id', $creator->id);
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_retry', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->actingSuperAdmin();

        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])->assertOk();

        $payout->refresh();
        $this->assertSame(2, $payout->attempt);
        $this->assertContains("Idempotency-Key: charbook-payout-{$payout->id}-a2", $stripe->call('post /v1/transfers')['headers']);
        $this->assertSame(1, $stripe->count('post /v1/transfers'));
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_an_unanswered_transfer_is_confirmed_later_without_paying_twice(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => new \Stripe\Exception\ApiConnectionException('Timeout'),
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'processing');
        $payout = Payout::firstWhere('creator_id', $creator->id);
        $this->assertStringStartsWith('Sin confirmar', $payout->failure_reason);
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);

        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [
                ['id' => 'tr_qa_late', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn', 'transfer_group' => "charbook-payout-{$payout->id}"],
            ], 'has_more' => false, 'url' => '/v1/transfers']],
        ]);
        $this->travel(31)->minutes();

        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $payout->refresh();
        $this->assertSame('paid', $payout->status);
        $this->assertSame('tr_qa_late', $payout->stripe_transfer_id);
        $this->assertSame(0, $stripe->count('post /v1/transfers'));
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_an_admin_reject_returns_the_money_exactly_once(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $payout = app(PayoutService::class)->request($creator);
        $this->actingSuperAdmin();

        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'reject'])->assertOk();
        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'reject'])->assertOk();

        $this->assertSame('rejected', $payout->fresh()->status);
        $this->assertSame(3000, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertSame(1, CreatorCoinTransaction::where('source', 'payout_reversal')->count());
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_automatic_payouts_go_out_once_on_the_configured_day(): void
    {
        PlatformSettings::set('payouts.auto_enabled', true);

        $auto = $this->creatorWithEarnings(3000, 'acct_qa_auto');
        $manual = $this->creatorWithEarnings(3000, 'acct_qa_manual');
        CreatorWallet::where('user_id', $manual->id)->update(['auto_payouts' => false]);
        $small = $this->creatorWithEarnings(1000, 'acct_qa_small');
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_auto', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);

        PlatformSettings::set('payouts.auto_day', now()->day === 1 ? 2 : 1);
        $this->artisan('charbook:creator-payouts')->assertSuccessful();
        $this->assertSame(0, Payout::count());

        $this->artisan('charbook:creator-payouts', ['--auto' => true])->assertSuccessful();
        $this->artisan('charbook:creator-payouts', ['--auto' => true])->assertSuccessful();

        $this->assertSame(1, Payout::count());
        $payout = Payout::firstWhere('creator_id', $auto->id);
        $this->assertSame('auto', $payout->trigger);
        $this->assertSame('paid', $payout->status);
        $this->assertSame(1, $stripe->count('post /v1/transfers'));
        $this->assertSame(0, Payout::whereIn('creator_id', [$manual->id, $small->id])->count());
    }

    public function test_the_creator_toggles_automatic_payouts(): void
    {
        $creator = $this->creatorWithEarnings(0);
        Sanctum::actingAs($creator);

        $this->patchJson('/api/me/creator/payout-settings', ['auto_payouts' => false])
            ->assertOk()->assertJsonPath('auto_payouts', false);
        $this->assertFalse(CreatorWallet::firstWhere('user_id', $creator->id)->auto_payouts);

        $this->getJson('/api/me/creator/wallet')
            ->assertOk()
            ->assertJsonPath('auto_payouts', false)
            ->assertJsonPath('revenue_share_pct', 70)
            ->assertJsonPath('platform_fee_pct', 30)
            ->assertJsonPath('settlement.currency', 'mxn')
            ->assertJsonPath('payout_rules.min_usd', 25);
    }

    public function test_stripe_onboarding_opens_a_mexican_individual_account_and_returns_to_studio(): void
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $stripe = $this->stripe([
            'post /v1/accounts' => [200, ['id' => 'acct_qa_new', 'object' => 'account']],
            'post /v1/account_links' => [200, ['object' => 'account_link', 'url' => 'https://connect.stripe.com/setup/e/acct_qa_new/abc']],
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/connect')
            ->assertOk()
            ->assertJsonPath('url', 'https://connect.stripe.com/setup/e/acct_qa_new/abc');

        $account = $stripe->call('post /v1/accounts');
        $this->assertSame('MX', $account['params']['country']);
        $this->assertSame('individual', $account['params']['business_type']);
        $link = $stripe->call('post /v1/account_links');
        $this->assertSame('https://charbook.test/studio/monetizacion?connect=done', $link['params']['return_url']);
        $this->assertSame('https://charbook.test/studio/monetizacion?connect=retry', $link['params']['refresh_url']);
        $this->assertSame('eventually_due', $link['params']['collection_options']['fields']);
        $this->assertSame('acct_qa_new', $creator->fresh()->stripe_account_id);
    }

    public function test_admin_settings_require_an_exchange_rate_for_pesos(): void
    {
        $this->actingSuperAdmin();

        $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => null]])
            ->assertStatus(422);
        $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => 18.25]])
            ->assertOk();
        $this->putJson('/api/admin/monetization/settings', ['settings' => ['pricing.work_min_price' => 2000]])
            ->assertStatus(422);
        $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.currency' => 'eur']])
            ->assertStatus(422);

        $this->assertSame(18.25, (float) PlatformSettings::get('payouts.usd_exchange_rate'));
    }

    public function test_the_exchange_rate_rejects_typos_outside_a_plausible_peso_range(): void
    {
        $this->actingSuperAdmin();

        foreach ([170, 1.75, 9.99, 40.01, 1000, '17,5', 0, -17.5, false] as $typo) {
            $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => $typo]])
                ->assertStatus(422)
                ->json('errors');
            $this->assertCount(1, $errors['settings.payouts.usd_exchange_rate']);
        }

        $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => 170]])->json('errors');
        $this->assertSame(
            'El tipo de cambio debe estar entre 10 y 40 pesos por dólar. Revisa que no le sobre ni le falte un dígito.',
            $errors['settings.payouts.usd_exchange_rate'][0],
        );
        $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => '17,5']])->json('errors');
        $this->assertSame(
            'Escribe el tipo de cambio como número, con punto decimal (por ejemplo 17.5).',
            $errors['settings.payouts.usd_exchange_rate'][0],
        );
        $this->assertSame(17.5, (float) PlatformSettings::get('payouts.usd_exchange_rate'));

        foreach ([10, 18.25, 40] as $rate) {
            $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => $rate]])->assertOk();
            $this->assertSame((float) $rate, (float) PlatformSettings::get('payouts.usd_exchange_rate'));
        }
    }

    public function test_a_stored_rate_outside_the_range_keeps_payouts_closed(): void
    {
        PlatformSettings::set('payouts.usd_exchange_rate', 170);
        $creator = $this->creatorWithEarnings(3000);
        Sanctum::actingAs($creator);

        $this->getJson('/api/me/creator/wallet')
            ->assertOk()
            ->assertJsonPath('settlement.configured', false)
            ->assertJsonPath('settlement.exchange_rate', null);
        $this->postJson('/api/me/creator/payouts')
            ->assertStatus(422)
            ->assertJsonPath('errors.payout.0', 'Los retiros se están configurando. Inténtalo más tarde.');
        $this->assertSame(0, Payout::count());

        PlatformSettings::set('payouts.currency', 'usd');
        $this->actingSuperAdmin();
        $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.currency' => 'mxn']])
            ->assertStatus(422)
            ->json('errors');
        $this->assertSame(
            ['El tipo de cambio debe estar entre 10 y 40 pesos por dólar. Revisa que no le sobre ni le falte un dígito.'],
            $errors['settings.payouts.usd_exchange_rate'],
        );
        $this->assertSame('usd', PlatformSettings::get('payouts.currency'));
    }

    public function test_the_gem_value_rejects_typos_outside_a_safe_range(): void
    {
        $this->actingSuperAdmin();

        foreach ([0.1, 0.001, 1, 100, 0.0049, 0.0201, '0,01', 0, -0.01, false, null] as $typo) {
            $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['creator.coin_to_usd' => $typo]])
                ->assertStatus(422)
                ->json('errors');
            $this->assertCount(1, $errors['settings.creator.coin_to_usd']);
        }

        $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['creator.coin_to_usd' => 0.1]])->json('errors');
        $this->assertSame(
            'El valor de la CharGema debe estar entre 0.005 y 0.02 dólares. Revisa que no le sobre ni le falte un cero.',
            $errors['settings.creator.coin_to_usd'][0],
        );
        $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['creator.coin_to_usd' => '0,01']])->json('errors');
        $this->assertSame(
            'Escribe el valor de la CharGema como número, con punto decimal (por ejemplo 0.01).',
            $errors['settings.creator.coin_to_usd'][0],
        );
        $errors = $this->putJson('/api/admin/monetization/settings', ['settings' => ['creator.coin_to_usd' => null]])->json('errors');
        $this->assertSame(
            'Escribe el valor de la CharGema en dólares (por ejemplo 0.01).',
            $errors['settings.creator.coin_to_usd'][0],
        );
        $this->assertSame(0.01, (float) PlatformSettings::get('creator.coin_to_usd'));

        foreach ([0.005, 0.0125, 0.02] as $value) {
            $this->putJson('/api/admin/monetization/settings', ['settings' => ['creator.coin_to_usd' => $value]])->assertOk();
            $this->assertSame($value, (float) PlatformSettings::get('creator.coin_to_usd'));
        }
    }

    public function test_a_stored_gem_value_outside_the_range_keeps_payouts_closed(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        PlatformSettings::set('creator.coin_to_usd', 0.1);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')
            ->assertStatus(422)
            ->assertJsonPath('errors.payout.0', 'Los retiros se están configurando. Inténtalo más tarde.');
        $this->assertSame(0, Payout::count());
        $this->assertSame(3000, (int) CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);

        PlatformSettings::set('creator.coin_to_usd', 0.01);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_gem', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);

        $this->postJson('/api/me/creator/payouts')
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.amount_local', '525.00');
        $this->assertSame('30.00', (string) Payout::firstWhere('creator_id', $creator->id)->amount_usd);
    }

    public function test_gems_are_never_minted_with_an_out_of_range_gem_value(): void
    {
        $creator = $this->creatorWithEarnings(0);
        $ledger = app(CreatorLedgerService::class);

        PlatformSettings::set('creator.coin_to_usd', 0.001);
        $ledger->creditPendingMicroUsd($creator->id, 10_000, 'unlock', null, 'qa-mint-bad-'.$creator->id);
        $this->assertSame(1, (int) CreatorWallet::firstWhere('user_id', $creator->id)->pending_coins);

        PlatformSettings::set('creator.coin_to_usd', 0.01);
        $ledger->creditPendingMicroUsd($creator->id, 10_000, 'unlock', null, 'qa-mint-good-'.$creator->id);
        $this->assertSame(2, (int) CreatorWallet::firstWhere('user_id', $creator->id)->pending_coins);
    }

    public function test_monetization_setting_changes_record_who_changed_what(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);

        $this->putJson('/api/admin/monetization/settings', ['settings' => [
            'payouts.usd_exchange_rate' => 18.25,
            'payouts.fee_pct' => PlatformSettings::get('payouts.fee_pct'),
        ]])->assertOk();

        $log = DB::table('admin_audit_logs')->where('action', 'monetization.settings_update')->sole();
        $this->assertSame($admin->id, (int) $log->admin_id);
        $this->assertSame('platform_settings', $log->entity_type);
        $this->assertSame(
            ['before' => ['payouts.usd_exchange_rate' => 17.5], 'after' => ['payouts.usd_exchange_rate' => 18.25]],
            json_decode($log->changes, true),
        );

        $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => 18.25]])->assertOk();
        $this->putJson('/api/admin/monetization/settings', ['settings' => ['payouts.usd_exchange_rate' => 170]])->assertStatus(422);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'monetization.settings_update')->count());
    }

    public function test_suspended_and_banned_creators_get_no_automatic_payout(): void
    {
        PlatformSettings::set('payouts.auto_enabled', true);

        $suspended = $this->creatorWithEarnings(3000, 'acct_qa_suspended');
        $suspended->forceFill(['account_status' => User::ACCOUNT_SUSPENDED, 'account_status_expires_at' => now()->addWeek()])->save();
        $banned = $this->creatorWithEarnings(3000, 'acct_qa_banned');
        $banned->forceFill(['account_status' => User::ACCOUNT_BANNED])->save();
        $active = $this->creatorWithEarnings(3000, 'acct_qa_active');
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_auto_active', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);

        $this->artisan('charbook:creator-payouts', ['--auto' => true])->assertSuccessful();

        $this->assertSame(['paid'], Payout::where('creator_id', $active->id)->pluck('status')->all());
        $this->assertSame(0, Payout::whereIn('creator_id', [$suspended->id, $banned->id])->count());
        $this->assertSame(1, $stripe->count('post /v1/transfers'));
        foreach ([$suspended, $banned] as $creator) {
            $this->assertSame(3000, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
            $this->assertLedgerMatchesWallet($creator->id);
        }
    }

    public function test_an_expired_suspension_does_not_hold_back_the_automatic_payout(): void
    {
        PlatformSettings::set('payouts.auto_enabled', true);

        $creator = $this->creatorWithEarnings(3000);
        $creator->forceFill(['account_status' => User::ACCOUNT_SUSPENDED, 'account_status_expires_at' => now()->subMinute()])->save();
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_expired', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);

        $this->artisan('charbook:creator-payouts', ['--auto' => true])->assertSuccessful();

        $this->assertSame('paid', Payout::firstWhere('creator_id', $creator->id)?->status);
        $this->assertSame(User::ACCOUNT_ACTIVE, $creator->fresh()->account_status);
    }

    public function test_the_payout_service_refuses_inactive_accounts_even_without_the_http_middleware(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $creator->forceFill(['account_status' => User::ACCOUNT_SUSPENDED, 'account_status_expires_at' => null])->save();

        try {
            app(PayoutService::class)->request($creator);
            $this->fail('Se esperaba que el retiro se rechazara.');
        } catch (ValidationException $e) {
            $this->assertSame(['Esta cuenta está suspendida o inhabilitada, así que no puede recibir retiros.'], $e->errors()['payout']);
        }

        $this->assertSame(0, Payout::count());
        $this->assertSame(3000, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
    }

    public function test_an_admin_cannot_resend_a_failed_payout_to_a_banned_creator(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'account_invalid', 'message' => 'La cuenta de destino no es válida.']]],
        ]);
        Sanctum::actingAs($creator);
        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'failed');
        $payout = Payout::firstWhere('creator_id', $creator->id);

        $creator->forceFill(['account_status' => User::ACCOUNT_BANNED])->save();
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_banned', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->actingSuperAdmin();

        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])
            ->assertStatus(422)
            ->assertJsonPath('errors.payout.0', 'Esta cuenta está suspendida o inhabilitada, así que no puede recibir retiros.');

        $this->assertSame('failed', $payout->fresh()->status);
        $this->assertSame(0, $stripe->count('post /v1/transfers'));
        $this->assertSame(3000, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_a_waiting_payout_is_held_while_the_creator_is_banned(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'get /v1/balance' => [200, ['object' => 'balance', 'available' => [['amount' => 10000, 'currency' => 'mxn']], 'pending' => [], 'livemode' => false]],
        ]);
        Sanctum::actingAs($creator);
        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'processing');
        $payout = Payout::firstWhere('creator_id', $creator->id);
        $this->assertStringStartsWith(PayoutService::WAITING_FUNDS_PREFIX, $payout->failure_reason);

        $creator->forceFill(['account_status' => User::ACCOUNT_BANNED])->save();
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_after_ban', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->actingSuperAdmin();
        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $payout->refresh();
        $this->assertSame('processing', $payout->status);
        $this->assertSame(PayoutService::ON_HOLD_PREFIX.'La cuenta del creador no está activa.', $payout->failure_reason);
        $this->assertSame(0, $stripe->count('post /v1/transfers'));
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertSame(0, CreatorCoinTransaction::where('creator_id', $creator->id)->where('source', 'payout_reversal')->count());

        $creator->forceFill(['account_status' => User::ACCOUNT_ACTIVE])->save();
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertSame(1, $stripe->count('post /v1/transfers'));
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_an_expired_suspension_does_not_hold_a_waiting_payout(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'get /v1/balance' => [200, ['object' => 'balance', 'available' => [['amount' => 10000, 'currency' => 'mxn']], 'pending' => [], 'livemode' => false]],
        ]);
        Sanctum::actingAs($creator);
        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'processing');
        $payout = Payout::firstWhere('creator_id', $creator->id);

        $creator->forceFill(['account_status' => User::ACCOUNT_SUSPENDED, 'account_status_expires_at' => now()->addMinutes(10)])->save();
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_expired_hold', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertSame(User::ACCOUNT_ACTIVE, $creator->fresh()->account_status);
        $this->assertSame(1, $stripe->count('post /v1/transfers'));
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_an_unconfirmed_payout_of_a_suspended_creator_is_held_without_refund_until_reactivation(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => new \Stripe\Exception\ApiConnectionException('Timeout'),
        ]);
        Sanctum::actingAs($creator);
        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'processing');
        $payout = Payout::firstWhere('creator_id', $creator->id);

        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'get /v1/balance' => [200, ['object' => 'balance', 'available' => [['amount' => 10000, 'currency' => 'mxn']], 'pending' => [], 'livemode' => false]],
        ]);
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();
        $this->assertStringStartsWith(PayoutService::UNCONFIRMED_PREFIX.PayoutService::WAITING_FUNDS_PREFIX, $payout->fresh()->failure_reason);

        $creator->forceFill(['account_status' => User::ACCOUNT_SUSPENDED, 'account_status_expires_at' => now()->addWeek()])->save();
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_after_suspension', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $payout->refresh();
        $this->assertSame('processing', $payout->status);
        $this->assertSame(PayoutService::UNCONFIRMED_PREFIX.PayoutService::ON_HOLD_PREFIX.'La cuenta del creador no está activa.', $payout->failure_reason);
        $this->assertSame(0, $stripe->count('post /v1/transfers'));
        $this->assertSame(0, CreatorCoinTransaction::where('creator_id', $creator->id)->where('source', 'payout_reversal')->count());

        $creator->forceFill(['account_status' => User::ACCOUNT_ACTIVE, 'account_status_expires_at' => null])->save();
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertSame(1, $stripe->count('post /v1/transfers'));
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_a_transfer_that_already_went_out_is_still_recorded_for_a_banned_creator(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => new \Stripe\Exception\ApiConnectionException('Timeout'),
        ]);
        Sanctum::actingAs($creator);
        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'processing');
        $payout = Payout::firstWhere('creator_id', $creator->id);

        $creator->forceFill(['account_status' => User::ACCOUNT_BANNED])->save();
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [
                ['id' => 'tr_qa_already_sent', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn', 'transfer_group' => "charbook-payout-{$payout->id}"],
            ], 'has_more' => false, 'url' => '/v1/transfers']],
        ]);
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $payout->refresh();
        $this->assertSame('paid', $payout->status);
        $this->assertSame('tr_qa_already_sent', $payout->stripe_transfer_id);
        $this->assertSame(0, $stripe->count('post /v1/transfers'));
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_reusing_a_purchase_key_never_gives_another_book_for_free(): void
    {
        [, $first] = $this->completeBook(300);
        [$secondCreator, $second] = $this->completeBook(300);
        $reader = $this->readerWithCoins(1000);
        Sanctum::actingAs($reader);

        $this->postJson("/api/books/{$first->slug}/purchase", ['idempotency_key' => 'same-key', 'expected_total' => 300])->assertCreated();
        $this->postJson("/api/books/{$second->slug}/purchase", ['idempotency_key' => 'same-key', 'expected_total' => 300])
            ->assertCreated()
            ->assertJsonPath('paid.premium', 300);

        $this->assertSame(400, Wallet::firstWhere('user_id', $reader->id)->premium_balance);
        $this->assertSame(2, BookPurchase::where('user_id', $reader->id)->count());
        $this->assertSame(122, CreatorWallet::firstWhere('user_id', $secondCreator->id)->pending_coins);
    }

    public function test_reusing_an_unlock_key_never_opens_another_chapter_for_free(): void
    {
        [$creator] = $this->completeBook(0);
        $series = $this->seriesBook($creator);
        $first = $this->chapter($series, 1, 20);
        $second = $this->chapter($series, 2, 20);
        $reader = $this->readerWithCoins(100);
        $unlocks = app(UnlockService::class);

        $unlocks->unlock($reader, $series, collect([$first]), 'single', null, 0, 'same-unlock');
        $unlocks->unlock($reader, $series, collect([$second]), 'single', null, 0, 'same-unlock');

        $this->assertSame(60, Wallet::firstWhere('user_id', $reader->id)->premium_balance);
        $this->assertSame(2, \App\Models\Unlock::where('user_id', $reader->id)->count());
    }

    public function test_a_ledger_key_cannot_be_reused_by_someone_else(): void
    {
        $wallets = app(WalletService::class);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $wallets->move($first->id, 'premium', 50, 'admin_adjust', 'shared-key');

        try {
            $wallets->move($second->id, 'premium', 50, 'admin_adjust', 'shared-key');
            $this->fail('Otra persona no puede reutilizar la clave de un movimiento.');
        } catch (ValidationException) {
        }
        $this->assertSame(0, (int) Wallet::firstWhere('user_id', $second->id)?->premium_balance);

        $ledger = app(CreatorLedgerService::class);
        $creatorA = User::factory()->create();
        $creatorB = User::factory()->create();
        $ledger->creditPending($creatorA->id, 10, 'creator_fund', null, 'shared-credit');

        try {
            $ledger->creditPending($creatorB->id, 10, 'creator_fund', null, 'shared-credit');
            $this->fail('Otro creador no puede reutilizar la clave de un crédito.');
        } catch (ValidationException) {
        }
        $this->assertSame(0, (int) CreatorWallet::firstWhere('user_id', $creatorB->id)?->pending_coins);
    }

    public function test_the_purchase_is_refused_when_the_price_changed(): void
    {
        [, $book] = $this->completeBook(300);
        $reader = $this->readerWithCoins(1000);
        Sanctum::actingAs($reader);

        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'old-price', 'expected_total' => 200])
            ->assertStatus(422)
            ->assertJsonValidationErrors('expected_total');

        $this->assertSame(1000, Wallet::firstWhere('user_id', $reader->id)->premium_balance);
        $this->assertSame(0, BookPurchase::where('user_id', $reader->id)->count());
    }

    public function test_owners_and_staff_read_a_paid_work_without_buying_it(): void
    {
        [$creator, $book] = $this->completeBook(300);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $unlocks = app(UnlockService::class);

        $owner = $unlocks->workAccess($creator, $book);
        $this->assertTrue($owner['access']);
        $this->assertSame('owner', $owner['reason']);
        $this->assertSame('staff', $unlocks->workAccess($admin, $book)['reason']);

        Sanctum::actingAs($creator);
        $this->getJson("/api/books/{$book->slug}/access")->assertOk()->assertJsonPath('work.reason', 'owner');
    }

    public function test_a_failed_lookup_never_refunds_an_unconfirmed_payout(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => new \Stripe\Exception\ApiConnectionException('Timeout'),
        ]);
        Sanctum::actingAs($creator);
        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'processing');
        $payout = Payout::firstWhere('creator_id', $creator->id);

        $stripe = $this->stripe([
            'get /v1/transfers' => [401, ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided.']]],
        ]);
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $creator->forceFill(['stripe_account_id' => null])->save();
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $payout->refresh();
        $this->assertSame('processing', $payout->status);
        $this->assertStringStartsWith(PayoutService::UNCONFIRMED_PREFIX, $payout->failure_reason);
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertSame(0, CreatorCoinTransaction::where('creator_id', $creator->id)->where('source', 'payout_reversal')->count());
        $this->assertSame(0, $stripe->count('post /v1/transfers'));
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_creators_must_verify_their_identity_before_withdrawing(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        CreatorWallet::where('user_id', $creator->id)->update(['identity_verified_at' => null]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')
            ->assertStatus(422)
            ->assertJsonPath('errors.payout.0', 'Verifica tu identidad (identificación oficial o pasaporte) antes de retirar.');

        $this->artisan('charbook:creator-payouts', ['--auto' => true])->assertSuccessful();
        $this->assertSame(0, Payout::count());
        $this->assertSame(3000, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
    }

    public function test_a_payout_waits_for_funds_instead_of_failing(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'get /v1/balance' => [200, ['object' => 'balance', 'available' => [['amount' => 10000, 'currency' => 'mxn']], 'pending' => [], 'livemode' => false]],
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')
            ->assertCreated()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonMissingPath('data.failure_reason')
            ->assertJsonMissingPath('data.stripe_transfer_id')
            ->assertJsonMissingPath('data.ledger_debit_id');

        $payout = Payout::firstWhere('creator_id', $creator->id);
        $this->assertStringStartsWith(PayoutService::WAITING_FUNDS_PREFIX, $payout->failure_reason);
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertSame(0, CreatorCoinTransaction::where('source', 'payout_reversal')->count());
        $this->assertSame(1, AdminAlert::where('code', 'payouts.waiting_funds')->count());

        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_funded', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->travel(31)->minutes();
        $this->artisan('charbook:creator-payouts')->assertSuccessful();

        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertSame(1, $stripe->count('post /v1/transfers'));
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_a_balance_error_from_stripe_keeps_the_payout_waiting(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'balance_insufficient', 'message' => 'Saldo insuficiente.']]],
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')->assertCreated()->assertJsonPath('data.status', 'processing');

        $payout = Payout::firstWhere('creator_id', $creator->id);
        $this->assertStringStartsWith(PayoutService::WAITING_FUNDS_PREFIX, $payout->failure_reason);
        $this->assertSame(2, $payout->attempt);
        $this->assertSame(0, CreatorCoinTransaction::where('source', 'payout_reversal')->count());
        $this->assertLedgerMatchesWallet($creator->id);

        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_after_topup', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->actingSuperAdmin();
        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertContains("Idempotency-Key: charbook-payout-{$payout->id}-a2", $stripe->call('post /v1/transfers')['headers']);
    }

    public function test_subscribers_opening_a_paid_book_count_for_the_creator_fund(): void
    {
        Storage::fake('public');
        Storage::fake('r2_books');
        [$creator, $book] = $this->completeBook(300);
        Storage::disk('public')->put($book->file_path, 'epub-bytes');
        $subscriber = User::factory()->create();
        Subscription::create([
            'user_id' => $subscriber->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);
        $buyer = $this->readerWithCoins(1000);

        Sanctum::actingAs($subscriber);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/books/{$book->slug}/purchase", ['idempotency_key' => 'buy-fund', 'expected_total' => 300])->assertCreated();
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();

        Sanctum::actingAs($creator);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();

        $this->assertSame(1, SubscriptionRead::count());
        $read = SubscriptionRead::first();
        $this->assertSame($subscriber->id, (int) $read->user_id);
        $this->assertSame('w:'.$book->id, $read->content_key);
        $this->assertSame(300, $read->weight_coins);
        $this->assertSame('premium_plus', $read->plan);
    }

    public function test_an_admin_retry_never_pays_a_creator_without_identity(): void
    {
        $creator = $this->creatorWithEarnings(3000);
        $payout = app(PayoutService::class)->request($creator);
        $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'account_invalid', 'message' => 'Cuenta inválida.']]],
        ]);
        $claimed = app(PayoutService::class)->claimForProcessing($payout);
        app(\App\Services\StripeService::class)->processPayout($claimed);
        $this->assertSame('failed', $payout->fresh()->status);

        CreatorWallet::where('user_id', $creator->id)->update(['identity_verified_at' => null]);
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_never', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->actingSuperAdmin();

        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])
            ->assertStatus(422)
            ->assertJsonPath('errors.payout.0', 'Verifica tu identidad (identificación oficial o pasaporte) antes de retirar.');

        $this->assertSame('failed', $payout->fresh()->status);
        $this->assertSame(0, $stripe->count('post /v1/transfers'));
        $this->assertSame(3000, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertLedgerMatchesWallet($creator->id);
    }

    public function test_coins_bought_cheaper_in_the_past_keep_the_creator_share_safe(): void
    {
        $package = \App\Models\CoinPackage::create(['name' => 'Bolsa QA', 'coins' => 500, 'bonus_coins' => 25, 'price_usd' => 4.99, 'is_active' => true]);
        $promo = \App\Models\CoinPackage::create(['name' => 'Promo QA', 'coins' => 1500, 'bonus_coins' => 0, 'price_usd' => 9.99, 'is_active' => false]);
        $buyer = User::factory()->create();
        \App\Models\StripeCoinPurchase::create([
            'stripe_checkout_session_id' => 'cs_qa_promo',
            'stripe_payment_intent_id' => 'pi_qa_promo',
            'stripe_charge_id' => 'ch_qa_promo',
            'user_id' => $buyer->id,
            'coin_package_id' => $promo->id,
            'original_coin_package_id' => $promo->id,
            'original_amount_cents' => 999,
            'currency' => 'usd',
            'base_coins' => 1500, 'bonus_coins' => 0, 'total_coins' => 1500,
            'status' => \App\Models\StripeCoinPurchase::STATUS_CONFIRMED,
        ]);

        $promoNetPerCoin = \App\Services\RevenueMath::netUsd(9.99) / 1500;
        $this->assertEqualsWithDelta($promoNetPerCoin, \App\Services\RevenueMath::netUsdPerCoin(), 1e-12);
        $this->assertSame('purchase', \App\Services\RevenueMath::netUsdPerCoinWithSource()['source']);
        $this->assertLessThan(\App\Services\RevenueMath::netUsd($package->price_usd) / 525, $promoNetPerCoin);
    }

    public function test_the_treasury_counts_only_what_creators_are_owed(): void
    {
        $owed = $this->creatorWithEarnings(5000, 'acct_qa_owed');
        $debtor = $this->creatorWithEarnings(0, 'acct_qa_debtor');
        CreatorWallet::where('user_id', $debtor->id)->update(['available_coins' => -5000]);
        $this->stripe([
            'get /v1/balance' => [200, ['object' => 'balance', 'available' => [['amount' => 100000, 'currency' => 'mxn']], 'pending' => [['amount' => 0, 'currency' => 'mxn']], 'livemode' => false]],
        ]);
        $this->actingSuperAdmin();

        $this->getJson('/api/admin/finance/treasury')
            ->assertOk()
            ->assertJsonPath('creators.available_gems', 5000)
            ->assertJsonPath('creators.debt_gems', 5000)
            ->assertJsonPath('creators.owed_local', 875)
            ->assertJsonPath('stripe.total_local', 1000)
            ->assertJsonPath('covered', true)
            ->assertJsonPath('free_local', 125)
            ->assertJsonPath('floor_source', 'reference');

        $this->assertSame(5000, CreatorWallet::firstWhere('user_id', $owed->id)->available_coins);
    }

    public function test_gems_sent_by_a_super_admin_are_owed_and_can_be_withdrawn(): void
    {
        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
        $creator = $this->creatorWithEarnings(0);
        $creator->assignRole('creator');
        $stripe = $this->stripe([
            'get /v1/transfers' => [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/transfers']],
            'post /v1/transfers' => [200, ['id' => 'tr_qa_gift', 'object' => 'transfer', 'amount' => 52500, 'currency' => 'mxn']],
        ]);
        $this->actingSuperAdmin();

        $this->postJson("/api/admin/users/{$creator->id}/gems", [
            'amount' => 3000,
            'reason' => 'Premio del concurso',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->getJson('/api/admin/finance/treasury')
            ->assertOk()
            ->assertJsonPath('creators.available_gems', 3000);

        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/payouts')
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.amount_local', '525.00');

        $this->assertSame(52500, (int) $stripe->call('post /v1/transfers')['params']['amount']);
        $this->assertSame(0, CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertLedgerMatchesWallet($creator->id);
    }

    private function completeBook(int $price, array $overrides = []): array
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $author = Author::create(['name' => 'QA Autora '.uniqid()]);

        $book = Book::create(array_merge([
            'title' => 'Novela QA '.uniqid(),
            'description' => 'Obra completa de prueba.',
            'author_id' => $author->id,
            'creator_id' => $creator->id,
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'libro_completo',
            'file_path' => 'books/novela-'.uniqid().'.epub',
            'file_type' => 'epub',
        ], $overrides));
        $book->forceFill(['work_coin_price' => $price])->save();

        return [$creator, $book->fresh()];
    }

    private function seriesBook(User $creator, ?string $title = null): Book
    {
        $author = Author::create(['name' => 'QA Serie '.uniqid()]);

        return Book::create([
            'title' => $title ?? 'Serie QA '.uniqid(),
            'description' => 'Serie de prueba.',
            'author_id' => $author->id,
            'creator_id' => $creator->id,
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
            'monetization' => ['free_chapters' => 0, 'packs' => [3, 5, 10]],
        ])->fresh();
    }

    private function chapter(Book $book, int $number, int $price, bool $published = true): Chapter
    {
        return Chapter::create([
            'book_id' => $book->id,
            'number' => $number,
            'title' => "Capítulo {$number}",
            'body' => 'Texto del capítulo.',
            'position' => $number,
            'is_published' => $published,
            'coin_price' => $price,
        ])->fresh();
    }

    private function readerWithCoins(int $coins): User
    {
        $reader = User::factory()->create();
        app(WalletService::class)->move($reader->id, 'premium', $coins, 'purchase', 'seed-'.$reader->id);

        return $reader;
    }

    private function creatorWithEarnings(int $availableCoins, string $account = 'acct_qa_creator'): User
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $creator->forceFill(['stripe_account_id' => $account])->save();
        CreatorWallet::create([
            'user_id' => $creator->id,
            'payouts_enabled' => true,
            'identity_verified_at' => now(),
            'identity_stripe_account_id' => $account,
        ]);

        if ($availableCoins > 0) {
            $ledger = app(CreatorLedgerService::class);
            $ledger->creditPending($creator->id, $availableCoins, 'unlock', null, 'seed-earnings-'.$creator->id);
            PlatformSettings::set('payouts.hold_days', 0);
            CreatorCoinTransaction::where('creator_id', $creator->id)->update(['available_at' => now()->subMinute()]);
            $ledger->releaseMatured();
            PlatformSettings::set('payouts.hold_days', 7);
        }

        return $creator->fresh();
    }

    private function actingSuperAdmin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);
    }

    private function stripe(array $routes): PaidWorksStripeStub
    {
        $routes += [
            'get /v1/balance' => [200, [
                'object' => 'balance',
                'available' => [['amount' => 10_000_000, 'currency' => 'mxn']],
                'pending' => [['amount' => 0, 'currency' => 'mxn']],
                'livemode' => false,
            ]],
        ];
        $stub = new PaidWorksStripeStub($routes);
        ApiRequestor::setHttpClient($stub);

        return $stub;
    }

    private function assertLedgerMatchesWallet(int $creatorId): void
    {
        $wallet = CreatorWallet::firstWhere('user_id', $creatorId);
        $sum = (int) CreatorCoinTransaction::where('creator_id', $creatorId)->sum('amount');

        $this->assertSame($sum, (int) $wallet->pending_coins + (int) $wallet->available_coins);
    }
}

final class PaidWorksStripeStub implements ClientInterface
{
    public array $calls = [];

    public function __construct(private readonly array $routes) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $key = strtolower((string) $method).' '.(string) parse_url((string) $absUrl, PHP_URL_PATH);
        parse_str((string) parse_url((string) $absUrl, PHP_URL_QUERY), $query);
        $this->calls[] = ['key' => $key, 'params' => array_merge($query, (array) $params), 'headers' => (array) $headers];

        $route = $this->routes[$key] ?? [404, ['error' => ['type' => 'invalid_request_error', 'message' => "Llamada inesperada: {$key}"]]];
        if ($route instanceof \Throwable) {
            throw $route;
        }

        return [json_encode($route[1], JSON_THROW_ON_ERROR), $route[0], []];
    }

    public function call(string $key): array
    {
        foreach ($this->calls as $call) {
            if ($call['key'] === $key) {
                return $call;
            }
        }

        throw new \RuntimeException("No hubo llamada {$key}");
    }

    public function count(string $key): int
    {
        return count(array_filter($this->calls, fn ($call) => $call['key'] === $key));
    }
}
