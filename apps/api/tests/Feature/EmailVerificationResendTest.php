<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationResendTest extends TestCase
{
    use RefreshDatabase;

    private const SEND = '/api/auth/email/send-verification';

    private const STATUS = '/api/auth/email/verification';

    private const VERIFY = '/api/auth/email/verify';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    private function actingAsUnverified(): User
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function lastCode(User $user): string
    {
        $code = null;
        Notification::assertSentTo(
            $user,
            VerifyEmailCodeNotification::class,
            function (VerifyEmailCodeNotification $notification) use (&$code) {
                $code = $notification->code;

                return true;
            },
        );

        return $code;
    }

    public function test_status_without_a_code(): void
    {
        $this->actingAsUnverified();

        $this->getJson(self::STATUS)
            ->assertOk()
            ->assertExactJson([
                'is_email_verified' => false,
                'code_active' => false,
                'expires_in_seconds' => 0,
                'retry_after_seconds' => 0,
                'sends_remaining' => 5,
            ]);
    }

    public function test_send_returns_both_clocks_and_never_leaks_the_code(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        $response = $this->postJson(self::SEND)
            ->assertOk()
            ->assertJsonPath('code_active', true)
            ->assertJsonPath('expires_in_seconds', 1800)
            ->assertJsonPath('retry_after_seconds', 60)
            ->assertJsonPath('sends_remaining', 4);

        $code = $this->lastCode($user);
        $body = $response->getContent();
        $this->assertStringNotContainsString($code, $body);
        $this->assertStringNotContainsString($user->email, $body);
        $this->assertStringNotContainsString('$2y$', $body);
        $this->assertStringNotContainsString('email_verify', $body);

        $this->getJson(self::STATUS)
            ->assertJsonPath('code_active', true)
            ->assertJsonPath('expires_in_seconds', 1800)
            ->assertJsonPath('retry_after_seconds', 60);
    }

    public function test_resend_inside_the_cooldown_is_rejected_with_the_real_wait(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        $this->postJson(self::SEND)->assertOk();
        $this->travel(20)->seconds();

        $this->postJson(self::SEND)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '40')
            ->assertJsonPath('retry_after_seconds', 40)
            ->assertJsonPath('sends_remaining', 4)
            ->assertJsonPath('message', 'Espera 40 segundos para pedir otro código.');

        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 1);
    }

    public function test_throttled_requests_are_not_reported_as_errors(): void
    {
        Notification::fake();
        $this->actingAsUnverified();
        $this->postJson(self::SEND)->assertOk();

        $reported = [];
        app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e::class;
        });

        $this->postJson(self::SEND)->assertStatus(429);
        $this->assertSame([], $reported);
    }

    public function test_resend_after_the_cooldown_replaces_the_previous_code(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        $this->postJson(self::SEND)->assertOk();
        $first = $this->lastCode($user);

        $this->travel(61)->seconds();
        $this->postJson(self::SEND)->assertOk()->assertJsonPath('sends_remaining', 3);
        $second = $this->lastCode($user);

        if ($first !== $second) {
            $this->postJson(self::VERIFY, ['code' => $first])->assertStatus(422);
        }

        $this->postJson(self::VERIFY, ['code' => $second])
            ->assertOk()
            ->assertJsonPath('is_email_verified', true);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_hourly_limit_blocks_until_its_window_ends(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::SEND)->assertOk();
            $this->travel(61)->seconds();
        }

        $response = $this->postJson(self::SEND)
            ->assertStatus(429)
            ->assertJsonPath('sends_remaining', 0)
            ->assertJsonPath('retry_after_seconds', 3600 - 5 * 61);
        $this->assertStringStartsWith('Alcanzaste el límite de códigos por ahora.', $response->json('message'));
        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 5);

        $this->travel(3600 - 5 * 61)->seconds();
        $this->postJson(self::SEND)->assertOk();
        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 6);
    }

    public function test_daily_limit_caps_sends_across_hours(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson(self::SEND)->assertOk();
            $this->travel($i === 4 ? 3600 : 61)->seconds();
        }

        $this->postJson(self::SEND)
            ->assertStatus(429)
            ->assertJsonPath('sends_remaining', 0)
            ->assertJsonPath('retry_after_seconds', 86400 - (4 * 61 + 3600 + 5 * 61));

        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 10);
    }

    public function test_too_many_wrong_attempts_invalidate_the_code(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        $this->postJson(self::SEND)->assertOk();
        $code = $this->lastCode($user);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::VERIFY, ['code' => $wrong])->assertStatus(422);
        }

        $this->postJson(self::VERIFY, ['code' => $code])->assertStatus(422);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->getJson(self::STATUS)->assertJsonPath('code_active', false);
    }

    public function test_attempts_are_counted_before_the_code_is_checked(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        $this->postJson(self::SEND)->assertOk();
        $code = $this->lastCode($user);

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit("email_verify_attempts:{$user->id}", 1800);
        }

        $this->postJson(self::VERIFY, ['code' => $code])->assertStatus(422);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->getJson(self::STATUS)->assertJsonPath('code_active', false);
    }

    public function test_status_reads_a_numeric_string_expiry(): void
    {
        $user = $this->actingAsUnverified();
        Cache::put("email_verify:{$user->id}", Hash::make('123456'), now()->addMinutes(30));
        Cache::put("email_verify:{$user->id}:expires_at", (string) (now()->getTimestamp() + 100), now()->addMinutes(30));

        $this->getJson(self::STATUS)
            ->assertJsonPath('code_active', true)
            ->assertJsonPath('expires_in_seconds', 100);
    }

    public function test_an_exhausted_code_stays_dead_until_a_new_one_is_sent(): void
    {
        Notification::fake();
        $user = $this->actingAsUnverified();

        $this->postJson(self::SEND)->assertOk();
        $code = $this->lastCode($user);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::VERIFY, ['code' => $wrong])->assertStatus(422);
        }

        Cache::put("email_verify:{$user->id}", Hash::make($code), now()->addMinutes(30));
        $this->postJson(self::VERIFY, ['code' => $code])->assertStatus(422);
        $this->assertNull($user->fresh()->email_verified_at);

        $this->travel(61)->seconds();
        $this->postJson(self::SEND)->assertOk();
        $this->postJson(self::VERIFY, ['code' => $this->lastCode($user)])->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_delivery_failure_is_reported_and_leaves_no_usable_code(): void
    {
        $this->actingAsUnverified();
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson(self::SEND)
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'No pudimos enviar el código. Inténtalo de nuevo en unos minutos.');

        $this->getJson(self::STATUS)
            ->assertJsonPath('code_active', false)
            ->assertJsonPath('retry_after_seconds', 60);
    }

    public function test_registration_sends_the_code_and_starts_the_cooldown(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/register', [
            'name' => 'Ana Lectora',
            'email' => 'ana@example.com',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
            'accept_terms' => true,
            'acknowledge_privacy' => true,
            'confirm_age' => true,
        ])->assertCreated();

        $user = User::where('email', 'ana@example.com')->firstOrFail();
        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 1);

        Sanctum::actingAs($user);
        $this->getJson(self::STATUS)
            ->assertJsonPath('code_active', true)
            ->assertJsonPath('retry_after_seconds', 60)
            ->assertJsonPath('sends_remaining', 4);
    }

    public function test_registration_still_succeeds_when_mail_delivery_fails(): void
    {
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson('/api/auth/register', [
            'name' => 'Ana Lectora',
            'email' => 'ana@example.com',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
            'accept_terms' => true,
            'acknowledge_privacy' => true,
            'confirm_age' => true,
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'ana@example.com', 'email_verified_at' => null]);
    }

    public function test_verified_user_gets_no_code(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($user);

        $this->postJson(self::SEND)
            ->assertOk()
            ->assertJsonPath('message', 'Tu correo ya está verificado.')
            ->assertJsonPath('is_email_verified', true);

        $this->getJson(self::STATUS)
            ->assertOk()
            ->assertJsonPath('is_email_verified', true)
            ->assertJsonPath('code_active', false);

        Notification::assertNothingSent();
    }

    public function test_status_requires_authentication(): void
    {
        $this->getJson(self::STATUS)->assertUnauthorized();
        $this->postJson(self::SEND)->assertUnauthorized();
    }
}
