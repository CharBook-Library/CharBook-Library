<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Tests\TestCase;

class LegalRouteProtectionTest extends TestCase
{
    private function middlewareFor(string $method, string $uri): array
    {
        return app('router')->getRoutes()->match(Request::create($uri, $method))->gatherMiddleware();
    }

    public function test_publishing_and_payout_routes_require_the_current_terms(): void
    {
        foreach ([
            ['PATCH', '/api/me/works/1'],
            ['POST', '/api/me/works/1/chapters'],
            ['PATCH', '/api/me/chapters/1'],
            ['POST', '/api/me/chapters/1/duplicate'],
            ['POST', '/api/me/imports/1/confirm'],
            ['POST', '/api/me/works/1/pages'],
            ['PATCH', '/api/me/works/1/monetization'],
            ['PATCH', '/api/me/creator/payout-settings'],
        ] as [$method, $uri]) {
            $this->assertContains('legal.current', $this->middlewareFor($method, $uri), "{$method} {$uri}");
        }
    }

    public function test_leaving_the_platform_never_requires_accepting_new_terms(): void
    {
        foreach ([['DELETE', '/api/me/account'], ['POST', '/api/billing/portal'], ['DELETE', '/api/me/works/1']] as [$method, $uri]) {
            $this->assertNotContains('legal.current', $this->middlewareFor($method, $uri), "{$method} {$uri}");
        }
    }

    public function test_public_legal_forms_have_their_own_rate_limits(): void
    {
        $this->assertContains('throttle:cookie-consents', $this->middlewareFor('POST', '/api/consents/cookies'));
        $this->assertContains('throttle:copyright-notices', $this->middlewareFor('POST', '/api/copyright-notices'));
        $this->assertContains('throttle:copyright-counters', $this->middlewareFor('POST', '/api/copyright-notices/DA-ABCDEF1234/counter'));
    }
}
