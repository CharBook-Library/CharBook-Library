<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AuthRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_uses_the_restrictive_auth_rate_limit(): void
    {
        Cache::clear();

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/auth/login', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/auth/login', [])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    public function test_login_limits_the_same_account_across_different_ips(): void
    {
        Cache::clear();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$attempt}"])
                ->postJson('/api/auth/login', [
                    'email' => 'target@example.test',
                    'password' => 'wrong-password',
                ])
                ->assertUnprocessable();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/auth/login', [
                'email' => 'TARGET@example.test',
                'password' => 'wrong-password',
            ])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }
}
