<?php

namespace Tests\Feature;

use App\Models\AdReward;
use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\CoinTransaction;
use App\Models\Unlock;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AdRewardService;
use App\Services\PlatformSettings;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RewardsAndAdsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }
    }

    public function test_wallet_explains_where_reward_coins_come_from(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('unlock_discount_pct', 0)
            ->assertJsonPath('reward_limits.daily_cap', 10)
            ->assertJsonPath('reward_limits.ad_daily_cap', 5)
            ->assertJsonPath('reward_limits.weekly_cap', 50)
            ->assertJsonPath('reward_limits.earned_this_week', 0)
            ->assertJsonPath('rewards.daily_login', 1)
            ->assertJsonPath('rewards.daily_claimed', false)
            ->assertJsonPath('rewards.per_ad', 1)
            ->assertJsonPath('rewards.book_complete', 2)
            ->assertJsonPath('rewards.streak_bonus', 3)
            ->assertJsonPath('rewards.streak_length', 7)
            ->assertJsonPath('rewards.streak_days', 0)
            ->assertJsonPath('ads.available', true)
            ->assertJsonPath('ads.test_mode', true);
    }

    public function test_daily_reward_is_paid_once_and_a_second_claim_says_it_was_already_claimed(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/rewards/daily-login')
            ->assertOk()
            ->assertJsonPath('granted', 1)
            ->assertJsonPath('already_claimed', false)
            ->assertJsonPath('streak_days', 1);

        $this->postJson('/api/rewards/daily-login')
            ->assertOk()
            ->assertJsonPath('granted', 0)
            ->assertJsonPath('already_claimed', true)
            ->assertJsonPath('streak_bonus', 0);

        $this->assertSame(1, (int) Wallet::firstWhere('user_id', $user->id)->reward_balance);
        $this->assertSame(1, CoinTransaction::where('user_id', $user->id)->where('type', 'daily_login')->count());
        $this->getJson('/api/wallet')->assertJsonPath('rewards.daily_claimed', true);
    }

    public function test_a_daily_claim_that_hits_the_cap_still_counts_as_claimed(): void
    {
        $user = User::factory()->create();
        app(WalletService::class)->move($user->id, 'reward', 50, 'admin_adjust', 'qa-gift-'.$user->id);
        Sanctum::actingAs($user);

        $this->postJson('/api/rewards/daily-login')
            ->assertOk()
            ->assertJsonPath('granted', 0)
            ->assertJsonPath('already_claimed', false)
            ->assertJsonPath('streak_days', 1);
        $this->postJson('/api/rewards/daily-login')
            ->assertOk()
            ->assertJsonPath('already_claimed', true);

        $this->getJson('/api/wallet')
            ->assertJsonPath('rewards.daily_claimed', true)
            ->assertJsonPath('rewards.streak_days', 1);
        $this->assertSame(50, (int) Wallet::firstWhere('user_id', $user->id)->reward_balance);
        $this->assertSame(
            [0],
            CoinTransaction::where('user_id', $user->id)->where('type', 'daily_login')->pluck('amount')->map(fn ($amount) => (int) $amount)->all(),
        );
    }

    public function test_a_negative_balance_can_still_receive_coins_but_not_spend_them(): void
    {
        $user = User::factory()->create();
        $wallets = app(WalletService::class);
        $wallets->reverse($user->id, 'premium', 50, 'refund', 'qa-debt-'.$user->id);

        $wallets->move($user->id, 'premium', 10, 'purchase', 'qa-topup-'.$user->id);
        $this->assertSame(-40, (int) Wallet::firstWhere('user_id', $user->id)->premium_balance);

        $this->expectException(ValidationException::class);
        $wallets->move($user->id, 'premium', -1, 'unlock', 'qa-spend-'.$user->id);
    }

    public function test_the_seventh_daily_claim_in_a_row_pays_the_streak_bonus_once(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $start = Carbon::parse('2026-11-02 15:00:00');

        for ($day = 0; $day < 6; $day++) {
            $this->travelTo($start->copy()->addDays($day));
            $this->postJson('/api/rewards/daily-login')
                ->assertOk()
                ->assertJsonPath('granted', 1)
                ->assertJsonPath('streak_bonus', 0)
                ->assertJsonPath('streak_days', $day + 1);
        }

        $this->travelTo($start->copy()->addDays(6));
        $this->getJson('/api/wallet')->assertJsonPath('rewards.streak_days', 6);
        $this->postJson('/api/rewards/daily-login')
            ->assertOk()
            ->assertJsonPath('granted', 1)
            ->assertJsonPath('streak_bonus', 3)
            ->assertJsonPath('streak_days', 7);
        $this->postJson('/api/rewards/daily-login')
            ->assertJsonPath('already_claimed', true)
            ->assertJsonPath('streak_bonus', 0);
        $this->getJson('/api/wallet')->assertJsonPath('rewards.streak_days', 7);

        $this->travelTo($start->copy()->addDays(7));
        $this->getJson('/api/wallet')->assertJsonPath('rewards.streak_days', 0);
        $this->postJson('/api/rewards/daily-login')
            ->assertJsonPath('granted', 1)
            ->assertJsonPath('streak_bonus', 0)
            ->assertJsonPath('streak_days', 1);

        $this->assertSame(1, CoinTransaction::where('user_id', $user->id)->where('type', 'streak')->count());
        $this->assertSame(11, (int) Wallet::firstWhere('user_id', $user->id)->reward_balance);
    }

    public function test_missing_a_day_restarts_the_streak(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $start = Carbon::parse('2026-11-02 15:00:00');

        foreach ([0, 1, 2] as $day) {
            $this->travelTo($start->copy()->addDays($day));
            $this->postJson('/api/rewards/daily-login')->assertJsonPath('streak_days', $day + 1);
        }

        $this->travelTo($start->copy()->addDays(4));
        $this->getJson('/api/wallet')->assertJsonPath('rewards.streak_days', 0);
        $this->postJson('/api/rewards/daily-login')
            ->assertJsonPath('granted', 1)
            ->assertJsonPath('streak_days', 1);
    }

    public function test_the_streak_bonus_still_respects_the_daily_cap(): void
    {
        PlatformSettings::set('rewards.daily_cap', 3);
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $start = Carbon::parse('2026-11-02 15:00:00');

        for ($day = 0; $day < 6; $day++) {
            $this->travelTo($start->copy()->addDays($day));
            $this->postJson('/api/rewards/daily-login')->assertJsonPath('granted', 1);
        }

        $this->travelTo($start->copy()->addDays(6));
        $this->postJson('/api/rewards/daily-login')
            ->assertJsonPath('granted', 1)
            ->assertJsonPath('streak_bonus', 2);

        $this->assertSame(3, (int) CoinTransaction::where('user_id', $user->id)
            ->where('currency', 'reward')
            ->whereDate('created_at', $start->copy()->addDays(6)->toDateString())
            ->sum('amount'));
    }

    public function test_ad_rewards_are_refused_while_no_ad_network_is_connected(): void
    {
        PlatformSettings::set('ads.dev_autoconfirm', false);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/wallet')
            ->assertJsonPath('ads.available', false)
            ->assertJsonPath('ads.test_mode', false);

        $this->postJson('/api/ads/session', ['placement' => 'reward_screen'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ads.0', 'Los anuncios con recompensa todavía no están disponibles.');

        $this->assertSame(0, AdReward::where('user_id', $user->id)->count());
        $this->assertSame(0, (int) (Wallet::firstWhere('user_id', $user->id)?->reward_balance ?? 0));
    }

    public function test_test_mode_ads_say_they_were_confirmed_without_a_real_ad(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/ads/session', ['placement' => 'reward_screen'])
            ->assertCreated()
            ->assertJsonPath('dev_confirmed', true)
            ->assertJsonPath('granted', 1);

        $this->assertSame(1, (int) Wallet::firstWhere('user_id', $user->id)->reward_balance);
    }

    public function test_open_ad_sessions_that_were_never_finished_are_capped(): void
    {
        $user = User::factory()->create();
        $ads = app(AdRewardService::class);

        for ($i = 0; $i < AdRewardService::MAX_PENDING_SESSIONS; $i++) {
            $ads->createSession($user, 'reward_screen');
        }

        try {
            $ads->createSession($user, 'reward_screen');
            $this->fail('Se esperaba el límite de anuncios abiertos.');
        } catch (ValidationException $e) {
            $this->assertSame(
                'Ya tienes anuncios abiertos sin terminar. Termina uno o espera unos minutos.',
                $e->errors()['ads'][0],
            );
        }

        $this->travel(AdRewardService::SESSION_TTL_MINUTES + 1)->minutes();
        $session = $ads->createSession($user, 'reward_screen');

        $this->assertSame('pending', $session->status);
        $this->assertSame(AdRewardService::MAX_PENDING_SESSIONS + 1, AdReward::where('user_id', $user->id)->count());
    }

    public function test_open_ad_sessions_count_toward_the_daily_ad_limit(): void
    {
        PlatformSettings::set('rewards.ad_daily_cap', 2);
        $user = User::factory()->create();
        $ads = app(AdRewardService::class);

        $ads->createSession($user, 'reward_screen');
        $ads->createSession($user, 'reward_screen');

        $this->expectException(ValidationException::class);
        $ads->createSession($user, 'reward_screen');
    }

    public function test_unlocks_refuse_a_price_the_reader_was_not_shown(): void
    {
        $reader = User::factory()->create();
        app(WalletService::class)->move($reader->id, 'premium', 100, 'purchase', 'qa-seed-'.$reader->id);
        [$book, $chapters] = $this->paidSeries(3, 10);
        Sanctum::actingAs($reader);

        $this->postJson("/api/chapters/{$chapters[0]->id}/unlock", [
            'use_reward' => 0,
            'expected_total' => 9,
            'idempotency_key' => 'qa-single-wrong',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.expected_total.0', 'El precio cambió. Revisa el precio nuevo antes de desbloquear.');
        $this->postJson("/api/books/{$book->slug}/unlock-pack", [
            'size' => 3,
            'from_chapter' => 1,
            'use_reward' => 0,
            'expected_total' => 30,
            'idempotency_key' => 'qa-pack-wrong',
        ])->assertUnprocessable();
        $this->assertSame(100, (int) Wallet::firstWhere('user_id', $reader->id)->premium_balance);
        $this->assertSame(0, Unlock::where('user_id', $reader->id)->count());

        $this->postJson("/api/chapters/{$chapters[0]->id}/unlock", [
            'use_reward' => 0,
            'expected_total' => 10,
            'idempotency_key' => 'qa-single-right',
        ])->assertCreated()->assertJsonPath('paid.total', 10);
        $this->assertSame(90, (int) Wallet::firstWhere('user_id', $reader->id)->premium_balance);
    }

    private function paidSeries(int $count, int $price): array
    {
        Config::set('scout.driver', null);
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $author = Author::create(['name' => 'Autora QA']);
        $book = Book::create([
            'title' => 'Serie QA',
            'description' => 'Serie para probar desbloqueos.',
            'author_id' => $author->id,
            'creator_id' => $creator->id,
            'access_type' => 'premium',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
            'monetization' => ['free_chapters' => 0, 'packs' => [3], 'pack_discount_pct' => ['3' => 5]],
        ]);
        $chapters = [];
        for ($number = 1; $number <= $count; $number++) {
            $chapters[] = Chapter::create([
                'book_id' => $book->id,
                'number' => $number,
                'position' => $number,
                'title' => 'Capítulo '.$number,
                'body' => 'Texto',
                'is_published' => true,
                'coin_price' => $price,
            ]);
        }

        return [$book->fresh(), $chapters];
    }
}
