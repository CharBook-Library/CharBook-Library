<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class PublicHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_a_healthy_database_without_cacheable_details(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJson([
                'ok' => true,
                'name' => 'CharBook Library API',
                'version' => 'v2',
                'db' => 'ok',
            ])
            ->assertJsonMissingPath('error');
    }

    public function test_health_returns_service_unavailable_when_database_is_down(): void
    {
        DB::shouldReceive('connection')
            ->once()
            ->andThrow(new RuntimeException('secret database connection detail'));

        $this->getJson('/api/health')
            ->assertServiceUnavailable()
            ->assertJson([
                'ok' => false,
                'db' => 'fail',
            ])
            ->assertJsonMissingPath('error')
            ->assertDontSee('secret database connection detail');
    }
}
