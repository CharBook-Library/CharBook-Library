<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogSITTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Las pruebas SIT del catálogo requieren PostgreSQL.');
        }
    }

    public function test_catalog_json_matches_persisted_postgresql_data(): void
    {
        $author = Author::create([
            'name' => 'Autora SIT '.str()->random(8),
        ]);
        $book = $this->createBook($author, [
            'title' => 'Café bajo la lluvia',
            'slug' => 'cafe-bajo-la-lluvia-'.str()->random(8),
            'description' => 'Una historia con acentos: áéíóú y ñ.',
            'rating_average' => 4.75,
            'rating_count' => 12,
            'is_featured' => true,
        ]);
        $this->createBook($author, [
            'is_published' => false,
            'slug' => 'borrador-sit-'.str()->random(8),
        ]);

        $response = $this->getJson('/api/books?sort=title&per_page=60');

        $response
            ->assertOk()
            ->assertJsonPath('data.0.id', $book->id)
            ->assertJsonPath('data.0.title', 'Café bajo la lluvia')
            ->assertJsonPath('data.0.slug', $book->slug)
            ->assertJsonPath('data.0.rating_average', 4.75)
            ->assertJsonPath('data.0.rating_count', 12)
            ->assertJsonPath('data.0.is_featured', true)
            ->assertJsonPath('data.0.author.id', $author->id)
            ->assertJsonPath('data.0.author.name', $author->name)
            ->assertJsonPath('meta.total', 1);
        $this->assertSame('Café bajo la lluvia', $book->fresh()->title);
    }

    public function test_catalog_query_returns_sixty_books_in_under_one_point_five_seconds(): void
    {
        $author = Author::create([
            'name' => 'Autora rendimiento SIT '.str()->random(8),
        ]);

        for ($index = 1; $index <= 60; $index++) {
            $this->createBook($author, [
                'title' => sprintf('Libro SIT %02d', $index),
                'slug' => sprintf('libro-sit-%02d-%s', $index, str()->random(6)),
            ]);
        }

        $startedAt = microtime(true);
        $response = $this->getJson('/api/books?sort=title&per_page=60');
        $durationMilliseconds = (microtime(true) - $startedAt) * 1000;

        $response->assertOk()->assertJsonCount(60, 'data');
        $this->assertLessThan(
            1500,
            $durationMilliseconds,
            sprintf('La consulta de catálogo tardó %.2f ms.', $durationMilliseconds)
        );
    }

    private function createBook(Author $author, array $overrides = []): Book
    {
        return Book::create(array_merge([
            'author_id' => $author->id,
            'title' => 'Libro SIT '.str()->random(8),
            'slug' => 'libro-sit-'.str()->random(8),
            'description' => 'Obra de prueba para integración.',
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'is_hidden' => false,
            'views_count' => 0,
            'total_readings_count' => 0,
            'rating_average' => 0,
            'rating_count' => 0,
        ], $overrides));
    }
}
