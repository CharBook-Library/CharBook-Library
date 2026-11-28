<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CreatorFollowersPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
    }

    public function test_followers_are_ranked_and_paginated_in_the_database(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $regular = User::factory()->count(25)->create();
        $basic = User::factory()->create([
            'creator_level' => 'basic',
            'creator_tier' => 'featured',
        ]);
        $verified = User::factory()->create([
            'creator_status' => 'approved',
            'creator_level' => null,
        ]);
        $verified->assignRole('creator');
        $featured = User::factory()->create([
            'creator_tier' => 'featured',
            'creator_level' => null,
        ]);
        $published = User::factory()->create(['creator_level' => null]);
        Book::factory()->create([
            'creator_id' => $published->id,
            'is_published' => true,
        ]);

        $owner->followers()->attach(
            $regular->push($basic, $verified, $featured, $published)->pluck('id')->all()
        );

        $first = $this->getJson('/api/me/creator/followers?page=1')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.total', 29)
            ->assertJsonCount(24, 'data');

        $this->assertSame(
            ['featured', 'verified', 'basic', 'basic'],
            array_column(array_slice($first->json('data'), 0, 4), 'creator_level'),
        );

        $this->getJson('/api/me/creator/followers?page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonCount(5, 'data');
    }
}
