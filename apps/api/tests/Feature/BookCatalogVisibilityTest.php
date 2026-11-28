<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Los carruseles públicos (featured / recent / popular) deben aplicar la política
 * pública canónica (publiclyVisible: publicado + no oculto + no soft-deleted) y
 * NUNCA exponer obras ocultas, borradores o eliminadas — conservando su orden y
 * límite actuales.
 */
class BookCatalogVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title, array $attrs = []): Book
    {
        return Book::factory()->create(array_merge([
            'title' => $title,
            'is_published' => true,
            'is_hidden' => false,
            'author_id' => Author::factory(),
        ], $attrs));
    }

    private function ids(array $data): array
    {
        return array_map(fn ($row) => $row['id'], $data);
    }

    /** Crea, para un carrusel, 4 obras con el mismo perfil salvo la visibilidad. */
    private function visibilityMatrix(array $shared = []): array
    {
        $visible = $this->book('Zorro Visible', $shared);
        $hidden = $this->book('Zorro Oculto', $shared + ['is_hidden' => true]);
        $draft = $this->book('Zorro Borrador', $shared + ['is_published' => false]);
        $deleted = $this->book('Zorro Borrado', $shared);
        $deleted->delete();

        return compact('visible', 'hidden', 'draft', 'deleted');
    }

    public function test_featured_excludes_non_public_books(): void
    {
        ['visible' => $visible, 'hidden' => $hidden, 'draft' => $draft, 'deleted' => $deleted]
            = $this->visibilityMatrix(['is_featured' => true]);

        $ids = $this->ids($this->getJson('/api/books/featured')->assertOk()->json('data'));

        $this->assertContains($visible->id, $ids);
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($draft->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    public function test_recent_excludes_non_public_books(): void
    {
        ['visible' => $visible, 'hidden' => $hidden, 'draft' => $draft, 'deleted' => $deleted]
            = $this->visibilityMatrix();

        $ids = $this->ids($this->getJson('/api/books/recent')->assertOk()->json('data'));

        $this->assertSame([$visible->id], $ids, 'recent solo debe listar el visible.');
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($draft->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    public function test_popular_excludes_non_public_books(): void
    {
        ['visible' => $visible, 'hidden' => $hidden, 'draft' => $draft, 'deleted' => $deleted]
            = $this->visibilityMatrix(['views_count' => 100]);

        $ids = $this->ids($this->getJson('/api/books/popular')->assertOk()->json('data'));

        $this->assertSame([$visible->id], $ids, 'popular solo debe listar el visible.');
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($draft->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    public function test_hidden_book_metadata_is_not_exposed_in_carousels(): void
    {
        $hidden = $this->book('Zorro Secreto', [
            'slug' => 'zorro-secreto-oculto',
            'is_hidden' => true,
            'is_featured' => true,
            'views_count' => 999,
        ]);

        foreach (['featured', 'recent', 'popular'] as $carousel) {
            $this->getJson("/api/books/{$carousel}")
                ->assertOk()
                ->assertJsonMissing(['id' => $hidden->id])
                ->assertJsonMissing(['slug' => 'zorro-secreto-oculto']);
        }
    }

    public function test_recent_order_and_limit_are_preserved(): void
    {
        // 13 visibles con created_at creciente → recent (desc) y límite 12.
        $books = [];
        for ($i = 0; $i < 13; $i++) {
            $books[] = $this->book("Libro {$i}", ['created_at' => now()->subMinutes(100 - $i)]);
        }
        // Una oculta reciente que NO debe colarse.
        $this->book('Oculto Reciente', ['is_hidden' => true, 'created_at' => now()]);

        $ids = $this->ids($this->getJson('/api/books/recent')->assertOk()->json('data'));

        $this->assertCount(12, $ids, 'Se conserva el límite de 12.');
        // El más reciente (i=12) va primero; el más antiguo visible (i=0) queda fuera.
        $this->assertSame($books[12]->id, $ids[0], 'Orden desc por created_at intacto.');
        $this->assertNotContains($books[0]->id, $ids, 'El 13.º más antiguo queda fuera del límite.');
    }

    public function test_popular_order_is_preserved(): void
    {
        $low = $this->book('Poco Visto', ['views_count' => 5]);
        $high = $this->book('Muy Visto', ['views_count' => 500]);
        $mid = $this->book('Medio', ['views_count' => 50]);

        $ids = $this->ids($this->getJson('/api/books/popular')->assertOk()->json('data'));

        $this->assertSame([$high->id, $mid->id, $low->id], $ids, 'Orden desc por views_count intacto.');
    }
}
