<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SsrRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'ssr-test-key-0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssr.key' => self::KEY, 'services.ssr.global_per_minute' => 3000]);
    }

    private function limits(array $server): array
    {
        $request = Request::create('/api/books/featured', 'GET', [], [], [], array_merge(['REMOTE_ADDR' => '10.0.0.5'], $server));
        $result = RateLimiter::limiter('api')($request);

        return array_map(fn (Limit $limit) => [$limit->key, $limit->maxAttempts], is_array($result) ? $result : [$result]);
    }

    public function test_requests_without_the_shared_key_are_limited_by_their_own_address(): void
    {
        $this->assertSame([['10.0.0.5', 60]], $this->limits([]));
        $this->assertSame([['10.0.0.5', 60]], $this->limits(['HTTP_X_SSR_CLIENT_IP' => '203.0.113.7']));
        $this->assertSame([['10.0.0.5', 60]], $this->limits(['HTTP_X_SSR_KEY' => 'wrong', 'HTTP_X_SSR_CLIENT_IP' => '203.0.113.7']));
    }

    public function test_the_web_server_is_limited_per_visitor_with_a_global_ceiling(): void
    {
        $this->assertSame(
            [['ssr-client:203.0.113.7', 60], ['ssr-global', 3000]],
            $this->limits(['HTTP_X_SSR_KEY' => self::KEY, 'HTTP_X_SSR_CLIENT_IP' => '203.0.113.7']),
        );
    }

    public function test_cached_web_server_requests_without_a_visitor_share_the_global_ceiling(): void
    {
        $this->assertSame([['ssr-global', 3000]], $this->limits(['HTTP_X_SSR_KEY' => self::KEY]));
        $this->assertSame([['ssr-global', 3000]], $this->limits(['HTTP_X_SSR_KEY' => self::KEY, 'HTTP_X_SSR_CLIENT_IP' => 'not-an-ip']));
    }

    public function test_a_short_or_missing_configured_key_is_never_trusted(): void
    {
        config(['services.ssr.key' => 'short-key']);
        $this->assertSame([['10.0.0.5', 60]], $this->limits(['HTTP_X_SSR_KEY' => 'short-key', 'HTTP_X_SSR_CLIENT_IP' => '203.0.113.7']));

        config(['services.ssr.key' => null]);
        $this->assertSame([['10.0.0.5', 60]], $this->limits(['HTTP_X_SSR_KEY' => '', 'HTTP_X_SSR_CLIENT_IP' => '203.0.113.7']));
    }

    public function test_one_busy_visitor_does_not_exhaust_the_budget_of_another(): void
    {
        $visitor = fn (string $ip) => ['X-SSR-Key' => self::KEY, 'X-SSR-Client-IP' => $ip];

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/books/featured', $visitor('203.0.113.7'))->assertOk();
        }

        $this->getJson('/api/books/featured', $visitor('203.0.113.7'))->assertStatus(429);
        $this->getJson('/api/books/featured', $visitor('198.51.100.4'))->assertOk();
    }
}
