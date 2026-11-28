<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fase 6 — Cuentas y sesiones: revocación automática de otras sesiones al
 * cambiar la contraseña (coherente con recuperación) e higiene de tokens.
 *
 * Se autentica con tokens Bearer REALES (no Sanctum::actingAs) para que
 * currentAccessToken() devuelva el token exacto y la lógica de "conservar la
 * sesión actual" quede verificada de verdad.
 */
class AccountSessionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_change_password_revokes_other_sessions_but_keeps_current(): void
    {
        $user = User::factory()->create(['password' => Hash::make('vieja-clave1')]);

        $current = $user->createToken('charbook-web');
        $user->createToken('charbook-mobile');
        $user->createToken('charbook-web');
        $this->assertSame(3, $user->tokens()->count());

        $this->withToken($current->plainTextToken)->patchJson('/api/me/password', [
            'current_password' => 'vieja-clave1',
            'password' => 'nueva-clave-2',
            'password_confirmation' => 'nueva-clave-2',
        ])
            ->assertOk()
            ->assertJsonPath('revoked_sessions', 2);

        // Solo sobrevive la sesión actual.
        $this->assertSame(1, $user->tokens()->count());
        $this->assertTrue($user->tokens()->where('id', $current->accessToken->id)->exists());
        $this->assertTrue(Hash::check('nueva-clave-2', $user->fresh()->password));
    }

    public function test_change_password_requires_current_password_when_set(): void
    {
        $user = User::factory()->create(['password' => Hash::make('vieja-clave1')]);
        Sanctum::actingAs($user);

        $this->patchJson('/api/me/password', [
            'password' => 'nueva-clave-2',
            'password_confirmation' => 'nueva-clave-2',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    }

    public function test_google_only_account_cannot_set_a_persistent_password_without_fresh_identity_confirmation(): void
    {
        $user = User::factory()->create([
            'google_id' => 'google-only-user',
            'password' => null,
        ]);
        $compromisedSession = $user->createToken('compromised-session');
        $legitimateSession = $user->createToken('legitimate-session');

        $response = $this->withToken($compromisedSession->plainTextToken)
            ->patchJson('/api/me/password', [
                'password' => 'persistente-2',
                'password_confirmation' => 'persistente-2',
            ]);

        $this->assertContains(
            $response->status(),
            [401, 403, 422],
            'Una sesión bearer no debe bastar para crear una credencial permanente en una cuenta OAuth.',
        );
        $this->assertNull($user->fresh()->password);
        $this->assertTrue($user->tokens()->whereKey($legitimateSession->accessToken->id)->exists());
    }

    // ═══════ Abuso del flujo de creación de contraseña (cuentas Google-only) ═══════

    /** Un código inventado no sirve: el bearer token sigue sin poder crear credencial. */
    public function test_google_only_account_cannot_set_password_with_a_wrong_code(): void
    {
        $user = $this->googleOnlyUser();
        $session = $user->createToken('compromised-session');

        $this->withToken($session->plainTextToken)
            ->patchJson('/api/me/password', [
                'email_code' => '000000',
                'password' => 'persistente-2',
                'password_confirmation' => 'persistente-2',
            ])->assertUnprocessable()->assertJsonValidationErrors('email_code');

        $this->assertNull($user->fresh()->password);
    }

    /** El código es de UN SOLO USO: reutilizarlo no vuelve a funcionar. */
    public function test_password_setup_code_cannot_be_reused(): void
    {
        $user = $this->googleOnlyUser();
        $code = $this->issueCode($user);
        $session = $user->createToken('sesion');

        $this->withToken($session->plainTextToken)
            ->patchJson('/api/me/password', [
                'email_code' => $code,
                'password' => 'primera-clave1',
                'password_confirmation' => 'primera-clave1',
            ])->assertOk();

        $this->assertTrue(Hash::check('primera-clave1', $user->fresh()->password));

        // Segundo intento con el MISMO código: ya no existe y además la cuenta
        // ya tiene contraseña, así que ahora manda current_password.
        $this->withToken($session->plainTextToken)
            ->patchJson('/api/me/password', [
                'email_code' => $code,
                'password' => 'segunda-clave1',
                'password_confirmation' => 'segunda-clave1',
            ])->assertUnprocessable();

        $this->assertTrue(Hash::check('primera-clave1', $user->fresh()->password));
    }

    /** Fuerza bruta: al agotar los intentos el código se invalida por completo. */
    public function test_password_setup_code_is_invalidated_after_repeated_failures(): void
    {
        $user = $this->googleOnlyUser();
        $code = $this->issueCode($user);
        $session = $user->createToken('sesion');

        for ($i = 0; $i < 5; $i++) {
            $this->withToken($session->plainTextToken)
                ->patchJson('/api/me/password', [
                    'email_code' => '111111',
                    'password' => 'clave-fuerza1',
                    'password_confirmation' => 'clave-fuerza1',
                ])->assertUnprocessable();
        }

        // Aunque ahora acierte, el código válido ya fue quemado por el abuso.
        $this->withToken($session->plainTextToken)
            ->patchJson('/api/me/password', [
                'email_code' => $code,
                'password' => 'clave-fuerza1',
                'password_confirmation' => 'clave-fuerza1',
            ])->assertUnprocessable();

        $this->assertNull($user->fresh()->password);
    }

    /** Crear la contraseña revoca las DEMÁS sesiones (posible token robado). */
    public function test_setting_first_password_revokes_other_sessions(): void
    {
        $user = $this->googleOnlyUser();
        $code = $this->issueCode($user);
        $current = $user->createToken('actual');
        $user->createToken('otra-1');
        $user->createToken('otra-2');

        $this->withToken($current->plainTextToken)
            ->patchJson('/api/me/password', [
                'email_code' => $code,
                'password' => 'nueva-clave1',
                'password_confirmation' => 'nueva-clave1',
            ])->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->assertTrue($user->tokens()->whereKey($current->accessToken->id)->exists());
    }

    /** Sin correo confirmado no hay canal de confianza: no se emite código. */
    public function test_password_challenge_requires_a_confirmed_email(): void
    {
        $user = User::factory()->create([
            'google_id' => 'google-user',
            'password' => null,
            'email_verified_at' => null,
        ]);
        $session = $user->createToken('sesion');

        $this->withToken($session->plainTextToken)
            ->postJson('/api/me/password/challenge')
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    /** Quien YA tiene contraseña no usa este flujo: debe usar current_password. */
    public function test_password_challenge_is_rejected_when_account_already_has_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('vieja-clave1')]);
        Sanctum::actingAs($user);

        $this->postJson('/api/me/password/challenge')
            ->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    // ───────── helpers ─────────

    private function googleOnlyUser(): User
    {
        return User::factory()->create([
            'google_id' => 'google-only-user',
            'password' => null,
            'email_verified_at' => now(),
        ]);
    }

    /**
     * Emite un código real por el flujo del servicio y lo captura de la
     * notificación (nunca se expone por API, así que el test lo lee del correo).
     */
    private function issueCode(User $user): string
    {
        \Illuminate\Support\Facades\Notification::fake();
        app(\App\Services\Account\PasswordSetupChallenge::class)->send($user);

        $code = null;
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $user,
            \App\Notifications\SetPasswordCodeNotification::class,
            function ($notification) use (&$code) {
                $code = $notification->code;

                return true;
            }
        );

        return (string) $code;
    }

    public function test_sessions_list_marks_current_and_can_revoke_specific(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('charbook-web');
        $other = $user->createToken('charbook-mobile');

        $list = $this->withToken($current->plainTextToken)
            ->getJson('/api/me/sessions')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $currentRow = collect($list)->firstWhere('id', $current->accessToken->id);
        $this->assertTrue($currentRow['current']);

        // Revocar la otra sesión.
        $this->withToken($current->plainTextToken)
            ->deleteJson("/api/me/sessions/{$other->accessToken->id}")->assertOk();
        $this->assertFalse($user->tokens()->where('id', $other->accessToken->id)->exists());
        $this->assertTrue($user->tokens()->where('id', $current->accessToken->id)->exists());
    }

    public function test_cannot_revoke_another_users_session(): void
    {
        $me = User::factory()->create();
        $victim = User::factory()->create();
        $victimToken = $victim->createToken('charbook-web');

        Sanctum::actingAs($me);
        // El endpoint borra scoped al usuario actual: el token ajeno sobrevive.
        $this->deleteJson("/api/me/sessions/{$victimToken->accessToken->id}")->assertOk();
        $this->assertTrue($victim->tokens()->where('id', $victimToken->accessToken->id)->exists());
    }
}
