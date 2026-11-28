<?php

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\RevenueMath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CoinPackageCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }
        foreach (['reader', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_super_admin_creates_the_recommended_packages_only_once(): void
    {
        $this->actingAsRole('super_admin');

        $this->getJson('/api/admin/coin-packages')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonCount(6, 'recommended');

        $this->postJson('/api/admin/coin-packages/recommended')
            ->assertCreated()
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('data.0.name', 'Puñado')
            ->assertJsonPath('data.5.name', 'Bóveda');

        $this->assertSame(
            [
                ['Puñado', 100, 0, '0.99'],
                ['Bolsa', 200, 10, '1.99'],
                ['Cofre', 500, 50, '4.99'],
                ['Baúl', 1000, 150, '9.99'],
                ['Tesoro', 2000, 400, '19.99'],
                ['Bóveda', 5000, 1250, '49.99'],
            ],
            CoinPackage::orderBy('sort')->get()
                ->map(fn (CoinPackage $package) => [$package->name, (int) $package->coins, (int) $package->bonus_coins, (string) $package->price_usd])
                ->all(),
        );
        $this->assertSame(6, CoinPackage::where('is_active', true)->count());
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'monetization.packages_recommended')->count());

        $this->postJson('/api/admin/coin-packages/recommended')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Ya hay paquetes configurados. Actívalos o desactívalos desde la lista.');
        $this->assertSame(6, CoinPackage::count());
    }

    public function test_recommended_packages_are_not_added_over_existing_or_inactive_packages(): void
    {
        CoinPackage::create(['name' => 'Viejo', 'coins' => 100, 'bonus_coins' => 0, 'price_usd' => 0.99, 'is_active' => false]);
        $this->actingAsRole('super_admin');

        $this->postJson('/api/admin/coin-packages/recommended')->assertUnprocessable();
        $this->assertSame(1, CoinPackage::count());
    }

    public function test_only_a_super_admin_can_create_the_recommended_packages(): void
    {
        $this->actingAsRole('admin');
        $this->postJson('/api/admin/coin-packages/recommended')->assertForbidden();

        $this->actingAsRole('reader');
        $this->postJson('/api/admin/coin-packages/recommended')->assertForbidden();

        $this->assertSame(0, CoinPackage::count());
    }

    public function test_recommended_packages_keep_what_creators_earn_per_coin_at_realistic_exchange_rates(): void
    {
        foreach ([null, 17.5, 20, 22] as $rate) {
            PlatformSettings::set('payouts.usd_exchange_rate', $rate);
            CoinPackage::query()->delete();
            $before = RevenueMath::netUsdPerCoin();

            foreach (CoinPackage::RECOMMENDED as $package) {
                CoinPackage::create($package + ['is_active' => true]);
            }

            $rows = RevenueMath::packageRows();
            $this->assertCount(6, $rows);
            foreach ($rows as $row) {
                $this->assertGreaterThan(0, $row['net_usd'], $row['name']);
                $this->assertGreaterThanOrEqual($before - 1e-9, $row['net_usd_per_coin'], $row['name'].' @ '.var_export($rate, true));
            }
            $this->assertEqualsWithDelta($before, RevenueMath::netUsdPerCoin(), 1e-9);
        }
    }

    public function test_readers_see_the_packages_in_order_on_the_wallet_page(): void
    {
        foreach (CoinPackage::RECOMMENDED as $package) {
            CoinPackage::create($package + ['is_active' => true]);
        }
        CoinPackage::where('name', 'Bóveda')->update(['is_active' => false]);

        $this->getJson('/api/coin-packages')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.name', 'Puñado')
            ->assertJsonPath('data.0.price_usd', '0.99')
            ->assertJsonPath('data.4.name', 'Tesoro');
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
