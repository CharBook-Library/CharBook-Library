<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\TwoFactorEmailCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TwoFactorEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_two_factor_requires_code_confirmation_before_enabling(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/me/two-factor/email/enable')
            ->assertOk()
            ->assertJsonPath('requires_confirmation', true);

        $user->refresh();
        $this->assertFalse($user->two_factor_enabled);
        $this->assertNotContains('email', $user->two_factor_methods ?? []);

        $code = null;
        Notification::assertSentTo(
            $user,
            TwoFactorEmailCodeNotification::class,
            function (TwoFactorEmailCodeNotification $notification) use (&$code) {
                $code = $notification->code;
                return preg_match('/^\d{6}$/', $notification->code) === 1;
            }
        );

        $wrongCode = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/me/two-factor/email/confirm', ['code' => $wrongCode])
            ->assertJsonValidationErrors(['code']);

        $response = $this->postJson('/api/me/two-factor/email/confirm', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('message', 'Verificacion por correo activada.');

        $user->refresh();
        $this->assertTrue($user->two_factor_enabled);
        $this->assertContains('email', $user->two_factor_methods);
        $this->assertNotEmpty($user->two_factor_recovery_codes);

        $plainRecoveryCodes = $response->json('recovery_codes');
        $this->assertIsArray($plainRecoveryCodes);
        $this->assertNotContains($plainRecoveryCodes[0], $user->two_factor_recovery_codes);
        $this->assertTrue(Hash::check($plainRecoveryCodes[0], $user->two_factor_recovery_codes[0]));

        $challenge = 'recovery-login-challenge';
        cache()->put("2fa_challenge:{$challenge}", $user->id, now()->addMinutes(10));

        $this->postJson('/api/auth/two-factor/verify', [
            'challenge' => $challenge,
            'method' => 'recovery',
            'code' => $plainRecoveryCodes[0],
        ])->assertOk()->assertJsonStructure(['token']);

        $user->refresh();
        $this->assertCount(7, $user->two_factor_recovery_codes);
    }

    public function test_email_two_factor_requires_verified_email(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/me/two-factor/email/enable')
            ->assertJsonValidationErrors(['email']);

        $user->refresh();
        $this->assertFalse($user->two_factor_enabled);
        Notification::assertNothingSent();
    }

    public function test_login_email_challenge_sends_and_verifies_real_code(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
        ]);
        $challenge = 'test-login-challenge';
        cache()->put("2fa_challenge:{$challenge}", $user->id, now()->addMinutes(10));

        $this->postJson('/api/auth/two-factor/challenge', [
            'challenge' => $challenge,
            'method' => 'email',
        ])->assertOk();

        $code = null;
        Notification::assertSentTo(
            $user,
            TwoFactorEmailCodeNotification::class,
            function (TwoFactorEmailCodeNotification $notification) use (&$code) {
                $code = $notification->code;
                return preg_match('/^\d{6}$/', $notification->code) === 1;
            }
        );

        $this->postJson('/api/auth/two-factor/verify', [
            'challenge' => $challenge,
            'method' => 'email',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'data' => ['id', 'name', 'email']]);

        $this->assertNull(cache()->get("2fa_challenge:{$challenge}"));
        $this->assertNull(cache()->get("2fa_code:{$challenge}"));

        $this->postJson('/api/auth/two-factor/verify', [
            'challenge' => $challenge,
            'method' => 'email',
            'code' => $code,
        ])->assertUnprocessable()->assertJsonValidationErrors(['challenge']);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_a_challenge_already_being_verified_cannot_issue_another_token(): void
    {
        $user = User::factory()->create([
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
            'two_factor_recovery_codes' => [Hash::make('FIRST-RECOV')],
        ]);
        $challenge = 'locked-login-challenge';
        cache()->put("2fa_challenge:{$challenge}", $user->id, now()->addMinutes(10));
        $input = ['challenge' => $challenge, 'method' => 'recovery', 'code' => 'FIRST-RECOV'];

        $lock = cache()->lock('2fa_consume:'.hash('sha256', "2fa_challenge:{$challenge}"), 600);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('/api/auth/two-factor/verify', $input)
                ->assertUnprocessable()->assertJsonValidationErrors(['challenge']);
            $this->assertSame(0, $user->tokens()->count());
            $this->assertCount(1, $user->fresh()->two_factor_recovery_codes);
        } finally {
            $lock->release();
        }

        $this->postJson('/api/auth/two-factor/verify', $input)
            ->assertOk()->assertJsonStructure(['token', 'data' => ['id', 'name', 'email']]);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_recovery_codes_cannot_be_used_in_two_different_challenges(): void
    {
        $user = User::factory()->create([
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
            'two_factor_recovery_codes' => [Hash::make('FIRST-RECOV'), 'LEGAC-CODES'],
        ]);

        foreach (['first-recovery-challenge', 'second-recovery-challenge'] as $challenge) {
            cache()->put("2fa_challenge:{$challenge}", $user->id, now()->addMinutes(10));
        }

        $verify = fn (string $challenge, string $code) => $this->postJson('/api/auth/two-factor/verify', [
            'challenge' => $challenge,
            'method' => 'recovery',
            'code' => $code,
        ]);

        $verify('first-recovery-challenge', 'FIRST-RECOV')->assertOk();
        $verify('second-recovery-challenge', 'FIRST-RECOV')
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $verify('second-recovery-challenge', 'legac-codes')->assertOk();

        $this->assertSame([], $user->fresh()->two_factor_recovery_codes);
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_two_factor_login_preserves_the_requested_session_duration(): void
    {
        $expectedDurations = [
            false => 8 * 60,
            true => 30 * 24 * 60,
        ];

        foreach ($expectedDurations as $remember => $expectedMinutes) {
            $recoveryCode = $remember ? 'REMEMBER-LOGIN' : 'SHORT-SESSION';
            $user = User::factory()->create([
                'email' => $remember ? 'remember@example.test' : 'short@example.test',
                'two_factor_enabled' => true,
                'two_factor_methods' => ['recovery'],
                'two_factor_recovery_codes' => [Hash::make($recoveryCode)],
            ]);

            $login = $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'password',
                'remember' => $remember,
            ])->assertOk()->assertJsonPath('two_factor_required', true);

            $challenge = $login->json('challenge');
            $this->postJson('/api/auth/two-factor/verify', [
                'challenge' => $challenge,
                'method' => 'recovery',
                'code' => $recoveryCode,
            ])->assertOk();

            $token = $user->tokens()->latest('id')->firstOrFail();
            $this->assertEqualsWithDelta(
                $expectedMinutes,
                now()->diffInMinutes($token->expires_at),
                1,
            );
            $this->assertNull(cache()->get("2fa_token_expires_at:{$challenge}"));
        }
    }

    public function test_google_user_without_password_can_disable_email_two_factor_with_email_code(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'password' => null,
            'google_id' => 'google-user-1',
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
            'two_factor_recovery_codes' => [Hash::make('ABCDE-ABCDE')],
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/me/two-factor/disable', ['method' => 'email'])
            ->assertJsonValidationErrors(['code']);

        $this->postJson('/api/me/two-factor/email/challenge')
            ->assertOk();

        $code = null;
        Notification::assertSentTo(
            $user,
            TwoFactorEmailCodeNotification::class,
            function (TwoFactorEmailCodeNotification $notification) use (&$code) {
                $code = $notification->code;
                return preg_match('/^\d{6}$/', $notification->code) === 1;
            }
        );

        $this->postJson('/api/me/two-factor/disable', [
            'method' => 'email',
            'verification_method' => 'email',
            'code' => $code,
        ])->assertOk();

        $user->refresh();
        $this->assertFalse($user->two_factor_enabled);
        $this->assertSame([], $user->two_factor_methods);
    }

    public function test_password_user_can_disable_two_factor_with_current_password(): void
    {
        $user = User::factory()->create([
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
            'two_factor_recovery_codes' => [Hash::make('ABCDE-ABCDE')],
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/me/two-factor/disable', [
            'method' => 'email',
            'password' => 'password',
        ])->assertOk();

        $user->refresh();
        $this->assertFalse($user->two_factor_enabled);
        $this->assertSame([], $user->two_factor_methods);
    }

    public function test_password_user_can_disable_email_two_factor_with_email_code(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
            'two_factor_recovery_codes' => [Hash::make('ABCDE-ABCDE')],
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/me/two-factor/email/challenge')
            ->assertOk();

        $code = null;
        Notification::assertSentTo(
            $user,
            TwoFactorEmailCodeNotification::class,
            function (TwoFactorEmailCodeNotification $notification) use (&$code) {
                $code = $notification->code;
                return preg_match('/^\d{6}$/', $notification->code) === 1;
            }
        );

        $this->postJson('/api/me/two-factor/disable', [
            'method' => 'email',
            'verification_method' => 'email',
            'code' => $code,
        ])->assertOk();

        $user->refresh();
        $this->assertFalse($user->two_factor_enabled);
        $this->assertSame([], $user->two_factor_methods);
    }

    public function test_recent_account_email_codes_remain_valid_until_one_is_used(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'two_factor_enabled' => true,
            'two_factor_methods' => ['email'],
            'two_factor_recovery_codes' => [Hash::make('ABCDE-ABCDE')],
        ]);
        Sanctum::actingAs($user);

        $codes = [];
        $this->postJson('/api/me/two-factor/email/challenge')->assertOk();
        $this->postJson('/api/me/two-factor/email/challenge')->assertOk();

        Notification::assertSentTo(
            $user,
            TwoFactorEmailCodeNotification::class,
            function (TwoFactorEmailCodeNotification $notification) use (&$codes) {
                $codes[] = $notification->code;
                return true;
            }
        );

        $this->assertCount(2, $codes);

        $this->postJson('/api/me/two-factor/disable', [
            'method' => 'email',
            'verification_method' => 'email',
            'code' => $codes[0],
        ])->assertOk();

        $user->refresh();
        $this->assertFalse($user->two_factor_enabled);
        $this->assertSame([], $user->two_factor_methods);
    }
}
