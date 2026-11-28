<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\TwoFactorEmailCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\TestCase;

/**
 * Regresión de seguridad — vida útil acotada de los tokens Sanctum.
 *
 * En la base local aparecieron 21 tokens con `expires_at` NULL (perpetuos):
 * credenciales que sobreviven a la revocación de sesiones. Causa: código antiguo
 * que llamaba `createToken()` sin `expiresAt`, apoyado en que
 * `config('sanctum.expiration')` era null (sin tope global).
 *
 * Estas pruebas fijan DOS contratos:
 *  1. Todos los emisores productivos (registro, login, "recordarme", Google web,
 *     Google móvil, 2FA) crean tokens con `expires_at` explícito, acotado y con
 *     la duración esperada; el token nunca aparece en logs.
 *  2. Defensa global: aunque alguien vuelva a crear un token SIN `expiresAt`,
 *     deja de ser válido tras el máximo global (30 días), no indefinidamente.
 */
class TokenExpirationTest extends TestCase
{
    use RefreshDatabase;

    /** Máximo global esperado, en minutos (30 días). */
    private const GLOBAL_MAX_MINUTES = 43200;

    /** @var list<string> mensajes+contexto de todo lo que se escribió a log */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Determinismo: el tope global no debe depender del entorno de CI.
        Config::set('sanctum.expiration', self::GLOBAL_MAX_MINUTES);

        // Captura TODO lo que se loguee para poder afirmar que el token en claro
        // nunca se escribe.
        $this->logged = [];
        Log::listen(function (MessageLogged $e): void {
            $this->logged[] = $e->message.' '.json_encode($e->context);
        });
    }

    // ───────────────────────── Emisores productivos ─────────────────────────

    public function test_registration_token_is_bounded(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Nuevo Lector',
            'email' => 'nuevo@example.com',
            'password' => 'clave-valida1',
            'password_confirmation' => 'clave-valida1',
            'accept_terms' => true,
            'acknowledge_privacy' => true,
            'confirm_age' => true,
        ])->assertCreated();

        $user = User::where('email', 'nuevo@example.com')->firstOrFail();
        $this->assertBoundedExpiry($this->latestToken($user), expectedMinutes: 8 * 60);
        $this->assertTokenNotLogged($response->json('token'));
    }

    public function test_normal_login_token_is_bounded_to_eight_hours(): void
    {
        $user = User::factory()->create([
            'email' => 'lector@example.com',
            'password' => Hash::make('clave-valida1'),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'lector@example.com',
            'password' => 'clave-valida1',
        ])->assertOk();

        $this->assertBoundedExpiry($this->latestToken($user), expectedMinutes: 8 * 60);
        $this->assertTokenNotLogged($response->json('token'));
    }

    public function test_remember_login_token_is_bounded_to_thirty_days(): void
    {
        $user = User::factory()->create([
            'email' => 'recordado@example.com',
            'password' => Hash::make('clave-valida1'),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'recordado@example.com',
            'password' => 'clave-valida1',
            'remember' => true,
        ])->assertOk();

        $this->assertBoundedExpiry($this->latestToken($user), expectedMinutes: 30 * 24 * 60);
        $this->assertTokenNotLogged($response->json('token'));
    }

    public function test_google_web_exchange_token_is_bounded_to_thirty_days(): void
    {
        $user = User::factory()->create(['email' => 'gweb@example.com', 'google_id' => 'google-web-subject']);
        $this->mockGoogleUser($user);

        $state = str_repeat('a', 43);
        $redirect = $this->withSession([
            'google_oauth_target' => 'web',
            'google_oauth_callback' => 'http://localhost/auth/google/callback',
            'google_oauth_client_state_hash' => hash('sha256', $state),
        ])->get('/auth/google/callback');

        // El callback NO pone el token en la URL: entrega un `code` de un solo uso.
        $location = $redirect->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        $this->assertArrayHasKey('code', $q);

        $response = $this->postJson('/api/auth/oauth/exchange', [
            'code' => $q['code'],
            'client_state' => $state,
        ])->assertOk();

        $this->assertBoundedExpiry($this->latestToken($user), expectedMinutes: 30 * 24 * 60);
        $this->assertTokenNotLogged($response->json('token'));
    }

    public function test_google_mobile_callback_token_is_bounded_to_thirty_days(): void
    {
        $user = User::factory()->create(['email' => 'gmobile@example.com', 'google_id' => 'google-mobile-subject']);
        $this->mockGoogleUser($user);

        $redirect = $this->withSession([
            'google_oauth_target' => 'mobile',
            'google_oauth_callback' => 'http://localhost/auth/google/callback',
            'google_oauth_mobile_redirect' => 'charbookreact://auth/callback',
        ])->get('/auth/google/callback');

        // El deep link móvil sí lleva el token; lo extraemos solo para afirmar
        // que NO se logueó, y validamos la expiración por la fila en BD.
        $location = (string) $redirect->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        $this->assertArrayHasKey('token', $q);

        $this->assertBoundedExpiry($this->latestToken($user), expectedMinutes: 30 * 24 * 60);
        $this->assertTokenNotLogged($q['token']);
    }

    public function test_two_factor_issued_token_respects_selected_duration(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
        ]);

        $challenge = 'expiry-2fa-challenge';
        cache()->put("2fa_challenge:{$challenge}", $user->id, now()->addMinutes(10));
        // Duración seleccionada en el login (aquí: sesión de 8h).
        cache()->put("2fa_token_expires_at:{$challenge}", now()->addHours(8)->timestamp, now()->addMinutes(10));

        $this->postJson('/api/auth/two-factor/challenge', [
            'challenge' => $challenge,
            'method' => 'email',
        ])->assertOk();

        $code = null;
        Notification::assertSentTo(
            $user,
            TwoFactorEmailCodeNotification::class,
            function ($notification) use (&$code) {
                $code = $notification->code;

                return true;
            }
        );

        $response = $this->postJson('/api/auth/two-factor/verify', [
            'challenge' => $challenge,
            'method' => 'email',
            'code' => $code,
        ])->assertOk();

        $this->assertBoundedExpiry($this->latestToken($user), expectedMinutes: 8 * 60);
        $this->assertTokenNotLogged($response->json('token'));
    }

    // ───────────────────────── Defensa global ─────────────────────────

    /**
     * Aunque un token se cree SIN `expiresAt` (regresión futura), la defensa
     * global de Sanctum lo invalida tras el máximo (30 días): NO queda perpetuo.
     * Se prueba con AUTENTICACIÓN real y tiempo simulado, no leyendo el config.
     */
    public function test_global_backstop_expires_a_token_created_without_explicit_expiry(): void
    {
        $user = User::factory()->create();
        // created_at = ahora; expires_at NULL en BD (el caso peligroso).
        $plain = $user->createToken('legacy-no-expiry')->plainTextToken;
        $this->assertNull(
            PersonalAccessToken::findToken($plain)->expires_at,
            'El escenario requiere un token con expires_at NULL en BD.'
        );

        // Hoy (dentro del máximo) el token autentica.
        $this->withToken($plain)->getJson('/api/user')->assertOk();

        // 31 días después, el tope global (30 días desde created_at) lo rechaza.
        $this->travel(31)->days();
        // forgetGuards() simula una petición HTTP NUEVA: en producción cada
        // request es un proceso fresco, pero en un test el guard memoiza el
        // usuario ya autenticado. Sin esto reusaría la sesión válida anterior.
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/user')->assertUnauthorized();
    }

    // ───────────────────────── Helpers ─────────────────────────

    private function latestToken(User $user): PersonalAccessToken
    {
        $token = PersonalAccessToken::where('tokenable_id', $user->id)
            ->where('tokenable_type', $user->getMorphClass())
            ->latest('id')
            ->first();

        $this->assertNotNull($token, 'Se esperaba un token emitido.');

        return $token;
    }

    /** El token existe, tiene expiración, no supera el máximo global y ~coincide. */
    private function assertBoundedExpiry(PersonalAccessToken $token, int $expectedMinutes): void
    {
        $this->assertNotNull($token->expires_at, 'El token no debe crearse sin expiración.');

        $minutesUntil = now()->diffInMinutes($token->expires_at, false);

        // No perpetuo y por debajo del tope global (con 1 min de margen).
        $this->assertGreaterThan(0, $minutesUntil, 'La expiración ya venció al crearse.');
        $this->assertLessThanOrEqual(
            self::GLOBAL_MAX_MINUTES + 1,
            $minutesUntil,
            'La duración supera el máximo global.'
        );

        // Coincide aproximadamente con lo esperado (±5 min de holgura).
        $this->assertEqualsWithDelta($expectedMinutes, $minutesUntil, 5);

        // Que NO haya ningún perpetuo tras el flujo.
        $this->assertSame(0, PersonalAccessToken::whereNull('expires_at')->count());
    }

    private function assertTokenNotLogged(?string $plainToken): void
    {
        $this->assertNotEmpty($plainToken, 'La prueba necesita el token en claro emitido.');
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString(
                $plainToken,
                $line,
                'El token en claro no debe aparecer en logs.'
            );
        }
    }

    private function mockGoogleUser(User $user): void
    {
        $googleUser = (new GoogleUser)
            ->setRaw(['sub' => $user->google_id, 'email_verified' => true])
            ->map(['id' => $user->google_id, 'email' => $user->email, 'name' => $user->name]);
        $driver = Mockery::mock();
        $driver->shouldReceive('redirectUrl')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }
}
