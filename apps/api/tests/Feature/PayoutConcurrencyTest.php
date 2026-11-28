<?php

namespace Tests\Feature;

use App\Models\CreatorCoinTransaction;
use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 7 (fix autorizado) — condición de carrera en el retry/reject de payouts.
 *
 * El fix es PURA protección de concurrencia: lockForUpdate + revalidación
 * atómica del estado antes de re-debitar/reponer. No cambia ninguna regla
 * financiera ni cálculo.
 *
 * lockForUpdate serializa los accesos concurrentes, por lo que la carrera
 * degenera en accesos secuenciales: basta demostrar que un segundo intento
 * sobre un payout ya reclamado NO vuelve a mover dinero. (SQLite :memory: no
 * ejerce locks reales entre conexiones; se valida la lógica del reclamo, que
 * es exactamente lo que el lock garantiza en PostgreSQL.)
 */
class PayoutConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['reader', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    private function verifiedCreator(): User
    {
        $creator = User::factory()->create();
        $creator->forceFill(['stripe_account_id' => 'acct_qa_concurrency_'.$creator->id])->save();

        return $creator->fresh();
    }

    private function actingSuperAdmin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);
    }

    public function test_multiple_retries_debit_available_coins_exactly_once(): void
    {
        $this->actingSuperAdmin();

        // Stripe no debe llamarse de verdad: el transfer se simula como 'paid'.
        $this->mock(StripeService::class, function ($mock) {
            $mock->shouldReceive('processPayout')->andReturnUsing(function (Payout $p) {
                $p->update(['status' => 'paid', 'processed_at' => now()]);

                return $p->fresh();
            });
        });

        $creator = $this->verifiedCreator();
        // Al fallar el intento previo, las monedas fueron repuestas: disponible = 100.
        CreatorWallet::create(['user_id' => $creator->id, 'available_coins' => 100, 'identity_verified_at' => now(), 'identity_stripe_account_id' => $creator->stripe_account_id]);
        $payout = Payout::create([
            'creator_id' => $creator->id,
            'coins_converted' => 100,
            'amount_usd' => 10.00,
            'fee_usd' => 0.50,
            'status' => 'failed',
        ]);

        // Tres retries (simulan la ráfaga concurrente serializada por el lock).
        for ($i = 0; $i < 3; $i++) {
            $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])->assertOk();
        }

        // Débito EXACTAMENTE una vez: disponible en 0 (no negativo), un solo asiento.
        $this->assertSame(0, (int) CreatorWallet::where('user_id', $creator->id)->value('available_coins'));
        $this->assertSame(1, CreatorCoinTransaction::where('creator_id', $creator->id)
            ->where('source', 'payout')->count());
        $this->assertSame('paid', $payout->fresh()->status);
    }

    public function test_multiple_rejects_refund_available_coins_exactly_once(): void
    {
        $this->actingSuperAdmin();

        $creator = User::factory()->create();
        // En 'requested' las monedas ya fueron debitadas: disponible = 0.
        CreatorWallet::create(['user_id' => $creator->id, 'available_coins' => 0]);
        $payout = Payout::create([
            'creator_id' => $creator->id,
            'coins_converted' => 100,
            'amount_usd' => 10.00,
            'fee_usd' => 0.50,
            'status' => 'requested',
        ]);

        for ($i = 0; $i < 3; $i++) {
            $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'reject'])->assertOk();
        }

        // Reposición EXACTAMENTE una vez: disponible = 100 (no 300).
        $this->assertSame(100, (int) CreatorWallet::where('user_id', $creator->id)->value('available_coins'));
        $this->assertSame('rejected', $payout->fresh()->status);
    }

    public function test_retry_on_requested_does_not_double_debit(): void
    {
        $this->actingSuperAdmin();

        $this->mock(StripeService::class, function ($mock) {
            $mock->shouldReceive('processPayout')->andReturnUsing(function (Payout $p) {
                $p->update(['status' => 'paid', 'processed_at' => now()]);

                return $p->fresh();
            });
        });

        $creator = $this->verifiedCreator();
        // 'requested' = monedas ya debitadas al pedir el retiro (disponible = 0).
        CreatorWallet::create(['user_id' => $creator->id, 'available_coins' => 0, 'identity_verified_at' => now(), 'identity_stripe_account_id' => $creator->stripe_account_id]);
        $payout = Payout::create([
            'creator_id' => $creator->id,
            'coins_converted' => 100,
            'amount_usd' => 10.00,
            'fee_usd' => 0.50,
            'status' => 'requested',
        ]);

        // retry sobre 'requested' NO debe re-debitar (ya estaba debitado).
        $this->patchJson("/api/admin/payouts/{$payout->id}", ['action' => 'retry'])->assertOk();

        $this->assertSame(0, (int) CreatorWallet::where('user_id', $creator->id)->value('available_coins'));
        $this->assertSame(0, CreatorCoinTransaction::where('creator_id', $creator->id)
            ->where('source', 'payout')->count());
    }
}
