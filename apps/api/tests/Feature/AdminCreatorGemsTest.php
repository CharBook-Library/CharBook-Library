<?php

namespace Tests\Feature;

use App\Models\CreatorCoinTransaction;
use App\Models\CreatorWallet;
use App\Models\RevenueEvent;
use App\Models\User;
use App\Services\CreatorLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminCreatorGemsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['reader', 'creator', 'moderator', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_super_admin_sends_withdrawable_gems_to_a_creator(): void
    {
        $creator = $this->creator();
        $admin = $this->actingSuperAdmin();

        $this->postJson("/api/admin/users/{$creator->id}/gems", $this->payload(1250, '  Premio del concurso  '))
            ->assertOk()
            ->assertJsonPath('amount', 1250)
            ->assertJsonPath('usd_value', 12.5)
            ->assertJsonPath('creator_gems.available', 1250)
            ->assertJsonPath('creator_gems.pending', 0)
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('message', "1,250 CharGemas (12.50 USD) enviadas a {$creator->name}.");

        $wallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertSame(1250, (int) $wallet->available_coins);
        $this->assertSame(0, (int) $wallet->pending_coins);
        $this->assertSame(1250, (int) $wallet->lifetime_coins);

        $transaction = CreatorCoinTransaction::firstWhere('creator_id', $creator->id);
        $this->assertSame('admin_grant', $transaction->source);
        $this->assertSame('available', $transaction->status);
        $this->assertSame(1250, (int) $transaction->amount);
        $this->assertSame($admin->id, $transaction->meta['admin_id']);
        $this->assertSame('Premio del concurso', $transaction->meta['reason']);

        $event = RevenueEvent::where('category', 'creator_grant')->sole();
        $this->assertSame($event->id, (int) $transaction->revenue_event_id);
        $this->assertSame($creator->id, (int) $event->creator_id);
        $this->assertSame('0.00', $event->gross_usd);
        $this->assertSame('12.50', $event->creator_usd);
        $this->assertSame('-12.50', $event->platform_usd);
        $this->assertSame($admin->id, $event->meta['admin_id']);

        $log = DB::table('admin_audit_logs')->where('action', 'user.gems_grant')->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, (int) $log->admin_id);
        $this->assertSame($creator->id, (int) $log->entity_id);
        $this->assertSame('Premio del concurso', $log->reason);
        $this->assertSame(1250, json_decode($log->changes, true)['after']['amount']);
    }

    public function test_only_super_admins_can_send_gems(): void
    {
        $creator = $this->creator();

        foreach (['admin', 'moderator', 'creator'] as $role) {
            $actor = User::factory()->create(['creator_status' => $role === 'creator' ? 'approved' : 'none']);
            $actor->assignRole($role);
            Sanctum::actingAs($actor);

            $this->postJson("/api/admin/users/{$creator->id}/gems", $this->payload(100))->assertForbidden();
        }

        $this->assertNoGemsMoved();
    }

    public function test_gems_only_go_to_active_creators_other_than_yourself(): void
    {
        $reader = User::factory()->create();
        $reader->assignRole('reader');
        $unapproved = User::factory()->create(['creator_status' => 'pending']);
        $unapproved->assignRole('creator');
        $withoutRole = User::factory()->create(['creator_status' => 'approved']);
        $suspended = $this->creator();
        $suspended->forceFill(['account_status' => User::ACCOUNT_SUSPENDED])->save();

        $admin = $this->actingSuperAdmin();
        $admin->forceFill(['creator_status' => 'approved'])->save();
        $admin->assignRole('creator');

        foreach ([$reader, $unapproved, $withoutRole] as $target) {
            $this->postJson("/api/admin/users/{$target->id}/gems", $this->payload(100))
                ->assertStatus(422)
                ->assertJsonPath('message', 'Solo puedes enviar CharGemas a creadores.');
        }

        $this->postJson("/api/admin/users/{$suspended->id}/gems", $this->payload(100))
            ->assertStatus(422)
            ->assertJsonPath('message', 'La cuenta de este creador no está activa.');

        $this->postJson("/api/admin/users/{$admin->id}/gems", $this->payload(100))
            ->assertStatus(422)
            ->assertJsonPath('message', 'No puedes enviarte CharGemas a ti mismo.');

        $this->assertNoGemsMoved();
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'user.gems_grant')->count());
    }

    public function test_amount_reason_and_key_are_validated(): void
    {
        $creator = $this->creator();
        $this->actingSuperAdmin();

        $invalid = [
            ['amount', ['amount' => 0]],
            ['amount', ['amount' => 100001]],
            ['amount', ['amount' => 12.5]],
            ['amount', ['amount' => 'mil']],
            ['amount', ['amount' => null]],
            ['reason', ['reason' => null]],
            ['reason', ['reason' => 'ok']],
            ['reason', ['reason' => str_repeat('a', 241)]],
            ['idempotency_key', ['idempotency_key' => null]],
            ['idempotency_key', ['idempotency_key' => 'no-es-una-clave']],
        ];

        foreach ($invalid as [$field, $override]) {
            $this->postJson("/api/admin/users/{$creator->id}/gems", array_merge($this->payload(100), $override))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->postJson("/api/admin/users/{$creator->id}/gems", $this->payload(100000))->assertOk();
        $this->assertSame(100000, (int) CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
    }

    public function test_a_retried_send_never_pays_twice(): void
    {
        $creator = $this->creator();
        $this->actingSuperAdmin();
        $payload = $this->payload(700, 'Compensación por error');

        $this->postJson("/api/admin/users/{$creator->id}/gems", $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', false);

        $retry = $this->postJson("/api/admin/users/{$creator->id}/gems", $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('creator_gems.available', 700);

        $this->postJson("/api/admin/users/{$creator->id}/gems", array_merge($payload, ['amount' => 900]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(700, (int) CreatorWallet::firstWhere('user_id', $creator->id)->available_coins);
        $this->assertSame(1, CreatorCoinTransaction::where('creator_id', $creator->id)->count());
        $this->assertSame($retry->json('transaction_id'), CreatorCoinTransaction::firstWhere('creator_id', $creator->id)->id);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'user.gems_grant')->count());
        $this->assertSame(1, RevenueEvent::where('category', 'creator_grant')->count());

        $this->postJson("/api/admin/users/{$creator->id}/gems", $this->payload(300, 'Segundo envío'))
            ->assertOk()
            ->assertJsonPath('creator_gems.available', 1000);
        $this->assertSame(2, DB::table('admin_audit_logs')->where('action', 'user.gems_grant')->count());
        $this->assertSame(2, RevenueEvent::where('category', 'creator_grant')->count());
        $this->assertSame(-10.0, (float) RevenueEvent::where('category', 'creator_grant')->sum('platform_usd'));
    }

    public function test_a_gem_key_cannot_be_reused_for_another_creator(): void
    {
        $first = $this->creator();
        $second = $this->creator();
        $ledger = app(CreatorLedgerService::class);

        $ledger->creditAdminGrant($first->id, 100, 'admin-gems:shared-key');

        try {
            $ledger->creditAdminGrant($second->id, 100, 'admin-gems:shared-key');
            $this->fail('La clave reutilizada debió rechazarse.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }

        $this->assertSame(0, (int) (CreatorWallet::firstWhere('user_id', $second->id)?->available_coins ?? 0));
        $this->assertSame(0, CreatorCoinTransaction::where('creator_id', $second->id)->count());
        $this->assertSame(1, RevenueEvent::where('category', 'creator_grant')->count());
    }

    public function test_an_expired_suspension_does_not_block_gems(): void
    {
        $expired = $this->creator();
        $expired->forceFill([
            'account_status' => User::ACCOUNT_SUSPENDED,
            'account_status_expires_at' => now()->subDay(),
        ])->save();
        $suspended = $this->creator();
        $suspended->forceFill([
            'account_status' => User::ACCOUNT_SUSPENDED,
            'account_status_expires_at' => now()->addDay(),
        ])->save();

        $this->actingSuperAdmin();

        $rows = collect($this->getJson('/api/admin/users?role=creator')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$expired->id]['creator_gems']['can_receive']);
        $this->assertFalse($rows[$suspended->id]['creator_gems']['can_receive']);

        $this->postJson("/api/admin/users/{$expired->id}/gems", $this->payload(250))
            ->assertOk()
            ->assertJsonPath('creator_gems.available', 250);
        $this->assertSame(User::ACCOUNT_ACTIVE, $expired->fresh()->account_status);

        $this->postJson("/api/admin/users/{$suspended->id}/gems", $this->payload(250))
            ->assertStatus(422)
            ->assertJsonPath('message', 'La cuenta de este creador no está activa.');
        $this->assertSame(0, CreatorCoinTransaction::where('creator_id', $suspended->id)->count());
    }

    public function test_the_creator_sees_the_gift_without_the_internal_reason(): void
    {
        $creator = $this->creator();
        $this->actingSuperAdmin();
        $this->postJson("/api/admin/users/{$creator->id}/gems", $this->payload(400, 'Nota privada del equipo'))->assertOk();

        Sanctum::actingAs($creator);

        $history = $this->getJson('/api/me/creator/transactions')
            ->assertOk()
            ->assertJsonPath('data.0.source', 'admin_grant')
            ->assertJsonPath('data.0.status', 'available')
            ->assertJsonPath('data.0.amount', 400);

        $this->assertStringNotContainsString('Nota privada del equipo', $history->getContent());
        $this->assertStringNotContainsString('admin_id', $history->getContent());

        $this->getJson('/api/me/creator/wallet')
            ->assertOk()
            ->assertJsonPath('available_coins', 400)
            ->assertJsonPath('pending_coins', 0);
    }

    public function test_super_admin_sees_creator_gem_balances_in_the_user_list(): void
    {
        $creator = $this->creator();
        $reader = User::factory()->create();
        $reader->assignRole('reader');
        CreatorWallet::create(['user_id' => $creator->id, 'available_coins' => 320, 'pending_coins' => 80]);

        $this->actingSuperAdmin();

        $rows = collect($this->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonPath('meta.gems.usd_per_gem', 0.01)
            ->assertJsonPath('meta.gems.currency', 'mxn')
            ->json('data'))->keyBy('id');

        $this->assertSame(['available' => 320, 'pending' => 80, 'can_receive' => true], $rows[$creator->id]['creator_gems']);
        $this->assertNull($rows[$reader->id]['creator_gems']);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/users')->assertOk()->assertJsonPath('meta.gems', null);
        foreach ($response->json('data') as $row) {
            $this->assertNull($row['creator_gems']);
        }
    }

    private function creator(): User
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $creator->assignRole('creator');

        return $creator;
    }

    private function actingSuperAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function payload(int $amount, string $reason = 'Bono de prueba'): array
    {
        return [
            'amount' => $amount,
            'reason' => $reason,
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    private function assertNoGemsMoved(): void
    {
        $this->assertSame(0, CreatorCoinTransaction::count());
        $this->assertSame(0, (int) CreatorWallet::sum('available_coins'));
    }
}
