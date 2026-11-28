<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Account\PasswordSetupChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Contrato de POST /me/password/challenge.
 *
 * Devuelve DOS relojes distintos y no debe confundirlos:
 *  - expires_in_minutes: cuándo caduca el código vigente;
 *  - retry_after_seconds: cuándo se puede pedir OTRO código (política real del
 *    limitador: 3 envíos por ventana; mientras queden, vale 0).
 */
class PasswordSetupChallengeTest extends TestCase
{
    use RefreshDatabase;

    private function googleOnlyUser(): User
    {
        return User::factory()->create([
            'google_id' => 'google-only-user',
            'password' => null,
            'email_verified_at' => now(),
        ]);
    }

    public function test_challenge_returns_both_clocks(): void
    {
        Notification::fake();
        $user = $this->googleOnlyUser();
        $token = $user->createToken('sesion');

        $this->withToken($token->plainTextToken)
            ->postJson('/api/me/password/challenge')
            ->assertOk()
            ->assertJsonPath('expires_in_minutes', 10)
            ->assertJsonPath('retry_after_seconds', 0); // quedan envíos: sin espera
    }

    /** Agotados los envíos, el cooldown pasa a ser el REAL del limitador. */
    public function test_retry_after_reflects_the_real_limiter_once_sends_are_exhausted(): void
    {
        Notification::fake();
        $user = $this->googleOnlyUser();
        $challenge = app(PasswordSetupChallenge::class);

        $last = null;
        for ($i = 0; $i < 3; $i++) {
            $last = $challenge->send($user);
        }

        // Tras el 3.º envío ya no quedan: debe anunciar una espera real (>0)
        // y acotada por la ventana del limitador (10 min).
        $this->assertGreaterThan(0, $last['retry_after_seconds']);
        $this->assertLessThanOrEqual(600, $last['retry_after_seconds']);
        $this->assertSame(10, $last['expires_in_minutes']);
    }

    /** La respuesta nunca filtra el código ni material sensible. */
    public function test_challenge_response_never_leaks_the_code(): void
    {
        Notification::fake();
        $user = $this->googleOnlyUser();
        $token = $user->createToken('sesion');

        $body = $this->withToken($token->plainTextToken)
            ->postJson('/api/me/password/challenge')
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString($user->email, $body);
        $this->assertStringNotContainsString('password_setup', $body); // clave de cache/limitador
        $this->assertStringNotContainsString('$2y$', $body);           // hash
        $this->assertDoesNotMatchRegularExpression('/\b\d{6}\b/', $body);
    }

    public function test_challenge_requires_authentication(): void
    {
        $this->postJson('/api/me/password/challenge')->assertUnauthorized();
    }

    // ═══════ Límite de envíos alcanzado: respuesta machine-readable ═══════

    /** Un envío permitido conserva el contrato normal (no lo rompe el cambio). */
    public function test_allowed_send_keeps_the_normal_contract(): void
    {
        Notification::fake();
        $user = $this->googleOnlyUser();
        $token = $user->createToken('sesion');

        $this->withToken($token->plainTextToken)
            ->postJson('/api/me/password/challenge')
            ->assertOk()
            ->assertJsonStructure(['message', 'expires_in_minutes', 'retry_after_seconds']);
    }

    /** Alcanzado el límite: 422 con retry_after_seconds entero y > 0. */
    public function test_rate_limited_send_returns_machine_readable_retry_after(): void
    {
        Notification::fake();
        $user = $this->googleOnlyUser();
        $token = $user->createToken('sesion');
        $challenge = app(PasswordSetupChallenge::class);

        // Consume la cuota real (3 envíos por ventana).
        for ($i = 0; $i < 3; $i++) {
            $challenge->send($user);
        }

        $response = $this->withToken($token->plainTextToken)
            ->postJson('/api/me/password/challenge')
            ->assertStatus(422)
            // El mensaje humano se conserva para quien ya lo mostraba.
            ->assertJsonValidationErrors('email');

        $retryAfter = $response->json('retry_after_seconds');
        $this->assertIsInt($retryAfter);
        $this->assertGreaterThan(0, $retryAfter);
        $this->assertLessThanOrEqual(600, $retryAfter);
    }

    /** Ni siquiera al limitar se filtra material sensible. */
    public function test_rate_limited_response_never_leaks_sensitive_data(): void
    {
        Notification::fake();
        $user = $this->googleOnlyUser();
        $token = $user->createToken('sesion');
        $challenge = app(PasswordSetupChallenge::class);

        for ($i = 0; $i < 3; $i++) {
            $challenge->send($user);
        }

        $body = $this->withToken($token->plainTextToken)
            ->postJson('/api/me/password/challenge')
            ->assertStatus(422)
            ->getContent();

        $this->assertStringNotContainsString($user->email, $body);
        $this->assertStringNotContainsString('password_setup', $body); // rate key
        $this->assertStringNotContainsString('$2y$', $body);           // hash
    }
}
