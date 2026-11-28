<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PruneRewardMovementsTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $today;

    private User $reader;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = Carbon::parse('2026-11-09 12:00:00');
        $this->travelTo($this->today);

        $this->reader = User::factory()->create();
        $this->other = User::factory()->create();
        $wallets = app(WalletService::class);
        $id = $this->reader->id;

        $this->at(60, function () use ($wallets, $id) {
            $wallets->move($id, 'reward', 2, 'book_complete', "book_complete:{$id}:1");
            $wallets->move($id, 'premium', 100, 'purchase', 'stripe:cs_test_prune');
        });
        $this->at(50, fn () => $wallets->move($id, 'reward', 26, 'admin_adjust'));
        $this->at(45, function () use ($wallets, $id) {
            $wallets->move($id, 'reward', 1, 'daily_login', "daily_login:{$id}:45");
            $wallets->move($id, 'reward', 1, 'ad_reward', 'ad:nonce-45-a');
            $wallets->move($id, 'reward', 1, 'ad_reward', 'ad:nonce-45-b');
        });
        $this->at(40, function () use ($wallets, $id) {
            $wallets->move($id, 'reward', -3, 'unlock', "unlock:{$id}:1");
            $wallets->move($this->other->id, 'reward', 1, 'daily_login', "daily_login:{$this->other->id}:40");
        });
        $this->at(35, fn () => $wallets->move($id, 'reward', 1, 'daily_login', "daily_login:{$id}:35"));
        $this->at(29, fn () => $wallets->move($id, 'reward', 1, 'daily_login', "daily_login:{$id}:29"));
        $this->at(1, function () use ($wallets, $id) {
            $wallets->move($id, 'reward', 1, 'ad_reward', 'ad:nonce-1');
            $wallets->move($this->other->id, 'reward', 1, 'daily_login', "daily_login:{$this->other->id}:1");
        });
    }

    public function test_old_login_and_ad_rewards_collapse_into_one_line_per_user(): void
    {
        $this->artisan('charbook:prune-reward-movements')
            ->expectsOutputToContain('Movimientos compactados: 5 de 2 usuarios.')
            ->assertSuccessful();

        $this->assertSame(
            ['daily_login:'.$this->reader->id.':29', 'ad:nonce-1'],
            $this->rewardKeys($this->reader),
        );
        $this->assertSame(['daily_login:'.$this->other->id.':1'], $this->rewardKeys($this->other));

        $rollup = $this->rollup($this->reader);
        $this->assertSame(4, (int) $rollup->amount);
        $this->assertSame('reward', $rollup->currency);
        $this->assertSame(4, $rollup->meta['movements']);
        $this->assertTrue($rollup->created_at->equalTo($this->today->copy()->subDays(35)));
        $this->assertSame(1, (int) $this->rollup($this->other)->amount);

        foreach (['book_complete', 'purchase', 'admin_adjust', 'unlock'] as $type) {
            $this->assertSame(1, CoinTransaction::where('user_id', $this->reader->id)->where('type', $type)->count(), $type);
        }

        $this->assertBalancesStillAddUp();
    }

    public function test_later_runs_merge_into_the_same_line(): void
    {
        $this->artisan('charbook:prune-reward-movements')->assertSuccessful();

        $this->travelTo($this->today->copy()->addDays(10));
        $this->artisan('charbook:prune-reward-movements')->assertSuccessful();

        $this->assertSame(1, CoinTransaction::where('user_id', $this->reader->id)->where('type', 'reward_rollup')->count());
        $rollup = $this->rollup($this->reader);
        $this->assertSame(5, (int) $rollup->amount);
        $this->assertSame(5, $rollup->meta['movements']);
        $this->assertSame(['ad:nonce-1'], $this->rewardKeys($this->reader));

        $this->assertBalancesStillAddUp();
    }

    public function test_dry_run_only_counts(): void
    {
        $before = CoinTransaction::count();

        $this->artisan('charbook:prune-reward-movements', ['--dry-run' => true])
            ->expectsOutputToContain('[DRY-RUN] Compactaría 5 movimientos de más de 30 días.')
            ->assertSuccessful();

        $this->assertSame($before, CoinTransaction::count());
        $this->assertSame(0, CoinTransaction::where('type', 'reward_rollup')->count());
    }

    public function test_never_touches_the_current_week(): void
    {
        $before = CoinTransaction::count();

        foreach (['7', '0', 'abc', ''] as $days) {
            $this->artisan('charbook:prune-reward-movements', ['--days' => $days])->assertExitCode(2);
        }

        $this->assertSame($before, CoinTransaction::count());
    }

    public function test_runs_every_night(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('charbook:prune-reward-movements')
            ->assertSuccessful();
    }

    private function at(int $daysAgo, callable $callback): void
    {
        $this->travelTo($this->today->copy()->subDays($daysAgo));
        $callback();
        $this->travelTo($this->today);
    }

    private function rewardKeys(User $user): array
    {
        return CoinTransaction::where('user_id', $user->id)
            ->whereIn('type', ['daily_login', 'ad_reward'])
            ->orderBy('id')
            ->pluck('idempotency_key')
            ->all();
    }

    private function rollup(User $user): CoinTransaction
    {
        return CoinTransaction::where('idempotency_key', 'reward_rollup:'.$user->id)->firstOrFail();
    }

    private function assertBalancesStillAddUp(): void
    {
        foreach ([$this->reader, $this->other] as $user) {
            $wallet = Wallet::where('user_id', $user->id)->firstOrFail();
            foreach (['premium' => 'premium_balance', 'reward' => 'reward_balance'] as $currency => $column) {
                $this->assertSame(
                    (int) $wallet->{$column},
                    (int) CoinTransaction::where('user_id', $user->id)->where('currency', $currency)->sum('amount'),
                    "{$currency} de {$user->id}",
                );
            }
        }
    }
}
