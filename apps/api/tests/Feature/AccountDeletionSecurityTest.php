<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountDeletionSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_account_requires_current_password_before_deletion(): void
    {
        $user = User::factory()->create(['password' => Hash::make('current-password')]);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/me/account', ['confirm' => 'ELIMINAR'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->deleteJson('/api/me/account', [
            'confirm' => 'ELIMINAR',
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->deleteJson('/api/me/account', [
            'confirm' => 'ELIMINAR',
            'password' => 'current-password',
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_account_with_financial_history_cannot_be_physically_deleted(): void
    {
        $user = User::factory()->create(['password' => Hash::make('current-password')]);
        CoinTransaction::create([
            'user_id' => $user->id,
            'currency' => 'premium',
            'amount' => 100,
            'balance_after' => 100,
            'type' => 'purchase',
        ]);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/me/account', [
            'confirm' => 'ELIMINAR',
            'password' => 'current-password',
        ])->assertConflict()
            ->assertJsonPath(
                'message',
                'Esta cuenta tiene historial financiero y requiere un proceso de cierre asistido.',
            );

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('coin_transactions', ['user_id' => $user->id]);
    }
}
