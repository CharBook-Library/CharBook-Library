<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GoogleOAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['reader', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        config([
            'app.frontend_url' => 'http://localhost:3000',
            'services.google.callback_url' => null,
            'services.google.mobile_redirect' => 'charbookreact://auth/callback',
        ]);
    }

    public function test_web_oauth_start_requires_a_browser_bound_state(): void
    {
        $this->get('/auth/google')->assertBadRequest();

        $driver = Mockery::mock();
        $driver->shouldNotReceive('stateless');
        $driver->shouldReceive('redirectUrl')
            ->once()
            ->with(Mockery::on(
                fn (string $url): bool => str_ends_with($url, '/auth/google/callback')
            ))
            ->andReturnSelf();
        $driver->shouldReceive('redirect')->once()->andReturn(
            new RedirectResponse('https://accounts.google.test/authorize')
        );
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($driver);

        $state = str_repeat('a', 43);
        $this->get('/auth/google?client_state='.$state)
            ->assertRedirect('https://accounts.google.test/authorize')
            ->assertSessionHas('google_oauth_client_state_hash', hash('sha256', $state));

        $this->assertNotSame($state, session('google_oauth_client_state_hash'));
    }

    public function test_callback_uses_one_time_exchange_instead_of_putting_a_token_in_the_url(): void
    {
        $state = str_repeat('b', 43);
        $user = User::factory()->create(['email' => 'oauth@example.test', 'google_id' => 'known-oauth-subject']);
        $this->mockGoogleUser($user);

        $callback = $this->withSession([
            'google_oauth_target' => 'web',
            'google_oauth_callback' => 'http://localhost/auth/google/callback',
            'google_oauth_client_state_hash' => hash('sha256', $state),
        ])->get('/auth/google/callback');

        $location = (string) $callback->headers->get('Location');
        $callback->assertRedirectContains('/auth/callback?code=');
        $this->assertStringNotContainsString('token=', $location);
        $this->assertSame(0, $user->tokens()->count());

        $code = $this->queryValue($location, 'code');
        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'client_state' => $state,
        ])->assertOk()->assertJsonStructure(['data', 'token']);

        $this->assertSame(1, $user->tokens()->count());

        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'client_state' => $state,
        ])->assertUnprocessable()->assertJsonValidationErrors(['code']);
    }

    public function test_exchange_rejects_a_code_from_another_browser_state(): void
    {
        $state = str_repeat('c', 43);
        $user = User::factory()->create(['email' => 'wrong-state@example.test', 'google_id' => 'known-state-subject']);
        $this->mockGoogleUser($user);

        $callback = $this->withSession([
            'google_oauth_target' => 'web',
            'google_oauth_callback' => 'http://localhost/auth/google/callback',
            'google_oauth_client_state_hash' => hash('sha256', $state),
        ])->get('/auth/google/callback');
        $code = $this->queryValue((string) $callback->headers->get('Location'), 'code');

        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'client_state' => str_repeat('d', 43),
        ])->assertUnprocessable()->assertJsonValidationErrors(['code']);

        $this->assertSame(0, $user->tokens()->count());

        $lock = Cache::lock('oauth_exchange:'.hash('sha256', $code).':consume', 120);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('/api/auth/oauth/exchange', [
                'code' => $code,
                'client_state' => $state,
            ])->assertUnprocessable()->assertJsonValidationErrors(['code']);
            $this->assertSame(0, $user->tokens()->count());
        } finally {
            $lock->release();
        }

        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'client_state' => $state,
        ])->assertOk()->assertJsonPath('data.id', $user->id);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_google_login_respects_two_factor_before_issuing_a_web_token(): void
    {
        $state = str_repeat('e', 43);
        $user = User::factory()->create([
            'email' => 'oauth-2fa@example.test',
            'google_id' => 'known-web-2fa-subject',
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
        ]);
        $this->mockGoogleUser($user);

        $callback = $this->withSession([
            'google_oauth_target' => 'web',
            'google_oauth_callback' => 'http://localhost/auth/google/callback',
            'google_oauth_client_state_hash' => hash('sha256', $state),
        ])->get('/auth/google/callback');
        $code = $this->queryValue((string) $callback->headers->get('Location'), 'code');

        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'client_state' => $state,
        ])->assertOk()
            ->assertJsonPath('two_factor_required', true)
            ->assertJsonStructure(['challenge', 'methods']);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_mobile_oauth_does_not_bypass_two_factor(): void
    {
        $user = User::factory()->create([
            'email' => 'mobile-2fa@example.test',
            'google_id' => 'known-mobile-2fa-subject',
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
        ]);
        $this->mockGoogleUser($user);

        $this->withSession([
            'google_oauth_target' => 'mobile',
            'google_oauth_mobile_redirect' => 'charbookreact://auth/callback',
            'google_oauth_callback' => 'http://localhost/auth/google/callback',
        ])->get('/auth/google/callback')
            ->assertRedirect('charbookreact://auth/callback?error=two_factor_required');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_google_registration_creates_only_a_reader_even_if_the_email_matches_admin_config(): void
    {
        $email = 'new.reader@gmail.com';
        config(['app.super_admin_email' => $email]);
        $state = str_repeat('r', 43);

        $this->mockGoogleIdentity('new-subject', $email);
        $callback = $this->webCallback($state)->assertRedirectContains('/auth/callback?code=');
        $user = User::where('email', $email)->firstOrFail();
        $this->assertSame('new-subject', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(['reader'], $user->getRoleNames()->all());

        $code = $this->queryValue((string) $callback->headers->get('Location'), 'code');
        $session = $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'client_state' => $state,
        ])->assertOk()->assertJsonPath('data.id', $user->id);

        $this->withToken($session->json('token'))->getJson('/api/admin/books')->assertForbidden();
    }

    public function test_google_email_never_links_an_existing_account_or_replaces_its_link(): void
    {
        $local = User::factory()->create(['email' => 'local@gmail.com']);
        $linked = User::factory()->create([
            'email' => 'linked@gmail.com',
            'google_id' => 'linked-subject',
        ]);
        $linked->assignRole('super_admin');

        $this->mockGoogleIdentity('unlinked-subject', 'LOCAL@gmail.com');
        $this->webCallback(str_repeat('l', 43))->assertRedirect('http://localhost:3000/login?error=oauth_failed');
        $this->assertNull($local->fresh()->google_id);
        $this->assertSame(0, $local->tokens()->count());

        $this->mockGoogleIdentity('other-subject', $linked->email);
        $this->webCallback(str_repeat('m', 43))->assertRedirect('http://localhost:3000/login?error=oauth_failed');
        $this->assertSame('linked-subject', $linked->fresh()->google_id);
        $this->assertTrue($linked->fresh()->hasRole('super_admin'));
        $this->assertSame(0, $linked->tokens()->count());
    }

    public function test_a_linked_google_subject_keeps_its_account_and_role_when_google_email_changes(): void
    {
        $user = User::factory()->create([
            'email' => 'original@example.test',
            'google_id' => 'known-subject',
        ]);
        $user->assignRole('super_admin');
        $state = str_repeat('p', 43);

        $this->mockGoogleIdentity('known-subject', 'changed@gmail.com');
        $callback = $this->webCallback($state)->assertRedirectContains('/auth/callback?code=');
        $code = $this->queryValue((string) $callback->headers->get('Location'), 'code');
        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'client_state' => $state,
        ])->assertOk()->assertJsonPath('data.id', $user->id);

        $this->assertSame('original@example.test', $user->fresh()->email);
        $this->assertTrue($user->fresh()->hasRole('super_admin'));
        $this->assertDatabaseMissing('users', ['email' => 'changed@gmail.com']);
    }

    public function test_google_requires_verified_identity_and_an_authoritative_email_for_new_accounts(): void
    {
        $user = User::factory()->create([
            'email' => 'unverified@gmail.com',
            'google_id' => 'unverified-subject',
        ]);

        $this->mockGoogleIdentity('unverified-subject', $user->email, verified: false);
        $this->webCallback(str_repeat('q', 43))->assertRedirect('http://localhost:3000/login?error=oauth_failed');
        $this->assertSame(0, $user->tokens()->count());

        $this->mockGoogleIdentity('external-subject', 'external@example.test');
        $this->webCallback(str_repeat('s', 43))->assertRedirect('http://localhost:3000/login?error=oauth_failed');
        $this->assertDatabaseMissing('users', ['email' => 'external@example.test']);

        $this->mockGoogleIdentity('workspace-subject', 'reader@example.test', hostedDomain: 'example.test');
        $this->webCallback(str_repeat('w', 43))->assertRedirectContains('/auth/callback?code=');
        $this->assertDatabaseHas('users', [
            'email' => 'reader@example.test',
            'google_id' => 'workspace-subject',
        ]);
    }

    public function test_google_rejects_ambiguous_legacy_subjects(): void
    {
        $first = User::factory()->create(['google_id' => 'duplicate-subject']);
        $second = User::factory()->create(['google_id' => 'duplicate-subject']);

        $this->mockGoogleIdentity('duplicate-subject', $first->email);
        $this->webCallback(str_repeat('u', 43))->assertRedirect('http://localhost:3000/login?error=oauth_failed');

        $this->assertSame(0, $first->tokens()->count());
        $this->assertSame(0, $second->tokens()->count());
    }

    public function test_mobile_google_start_and_callback_preserve_installed_app_and_expo_redirects(): void
    {
        $user = User::factory()->create(['google_id' => 'mobile-subject']);
        $driver = Mockery::mock();
        $driver->shouldNotReceive('stateless');
        $driver->shouldReceive('redirectUrl')->twice()
            ->with('http://localhost/auth/google/callback')->andReturnSelf();
        $driver->shouldReceive('redirect')->twice()
            ->andReturn(new RedirectResponse('https://accounts.google.test/authorize'));

        foreach (['charbookreact://auth/callback', 'exp://localhost:8081/--/auth/callback'] as $target) {
            Socialite::shouldReceive('driver')->once()->with('google')->andReturn($driver);
            $this->get('/auth/google/mobile?'.http_build_query(['redirect_uri' => $target]))
                ->assertRedirect('https://accounts.google.test/authorize')
                ->assertSessionHas('google_oauth_mobile_redirect', $target);

            $this->mockGoogleUser($user);
            $callback = $this->get('/auth/google/callback')->assertRedirectContains($target.'?token=');
            $token = $this->queryValue((string) $callback->headers->get('Location'), 'token');
            $this->assertStringContainsString('|', $token);
            $this->assertStringContainsString('no-store', $callback->headers->get('Cache-Control'));
        }

        $this->assertSame(2, $user->tokens()->where('name', 'charbook-mobile')->count());
    }

    private function webCallback(string $state)
    {
        return $this->withSession([
            'google_oauth_target' => 'web',
            'google_oauth_callback' => 'http://localhost/auth/google/callback',
            'google_oauth_client_state_hash' => hash('sha256', $state),
        ])->get('/auth/google/callback');
    }

    private function mockGoogleUser(User $user): void
    {
        $this->mockGoogleIdentity($user->google_id, $user->email);
    }

    private function mockGoogleIdentity(
        string $subject,
        string $email,
        bool $verified = true,
        ?string $hostedDomain = null,
    ): void {
        $googleUser = (new GoogleUser)
            ->setRaw(['sub' => $subject, 'email_verified' => $verified, 'hd' => $hostedDomain])
            ->map(['id' => $subject, 'email' => $email, 'name' => 'Google Test User', 'avatar' => null]);
        $driver = Mockery::mock();
        $driver->shouldNotReceive('stateless');
        $driver->shouldReceive('redirectUrl')
            ->once()
            ->with('http://localhost/auth/google/callback')
            ->andReturnSelf();
        $driver->shouldReceive('user')->once()->andReturn($googleUser);
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($driver);
    }

    private function queryValue(string $url, string $key): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $value = $query[$key] ?? null;
        $this->assertIsString($value);

        return $value;
    }
}
