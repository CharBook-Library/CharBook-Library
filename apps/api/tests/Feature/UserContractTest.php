<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Contrato de GET /api/user.
 *
 * `has_password` es un booleano DERIVADO que el cliente necesita para elegir
 * entre "cambiar contraseña" (exige la actual) y "crear contraseña" (exige un
 * código al correo). El endpoint nunca debe filtrar la credencial en sí.
 */
class UserContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_without_password_reports_has_password_false(): void
    {
        $user = User::factory()->create([
            'google_id' => 'google-only-user',
            'password' => null,
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('has_password', false);
    }

    public function test_user_with_password_reports_has_password_true(): void
    {
        $user = User::factory()->create(['password' => Hash::make('clave-valida1')]);
        Sanctum::actingAs($user);

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('has_password', true);
    }

    /** El hash de la contraseña jamás debe viajar al cliente, ni por otra clave. */
    public function test_user_endpoint_never_serializes_the_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('clave-valida1')]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/user')->assertOk();

        $response->assertJsonMissingPath('password');
        $response->assertJsonMissingPath('password_hash');

        // Ni el hash ni ningún fragmento suyo aparecen en el cuerpo completo.
        $body = $response->getContent();
        $this->assertStringNotContainsString($user->fresh()->password, $body);
        $this->assertStringNotContainsString('$2y$', $body);
    }

    public function test_user_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }
}
