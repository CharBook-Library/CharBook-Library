<?php

namespace Tests\Feature;

use App\Models\AffiliateLink;
use App\Models\Author;
use App\Models\Book;
use App\Models\Comment;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El catálogo aplicaba bien la visibilidad pública, pero los endpoints SATÉLITE
 * de un libro (reseñas, comentarios, enlaces de afiliado) no comprobaban nada:
 * bastaba conocer el slug para leer su contenido aunque el libro estuviera
 * despublicado, ocultado por moderación o en cuarentena.
 *
 * Además funcionaban como ORÁCULO DE EXISTENCIA: un slug oculto devolvía 200 y
 * uno inexistente 404, de modo que se podía distinguir «existe pero está oculto»
 * de «no existe». La política pública exige que sean indistinguibles.
 *
 * `ReadingController::chapters` ya lo hacía bien; estas pruebas extienden la
 * misma política canónica al resto.
 */
class HiddenBookSatelliteEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function libro(string $slug, array $extra = []): Book
    {
        $autor = Author::firstOrCreate(['name' => 'Autor QA'], ['slug' => 'autor-qa']);

        return Book::create(array_merge([
            'title' => 'Obra '.$slug,
            'slug' => $slug,
            'description' => 'x',
            'author_id' => $autor->id,
            'file_type' => 'epub',
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'is_hidden' => false,
        ], $extra));
    }

    private function conContenido(Book $libro): void
    {
        $usuario = User::factory()->create();

        Review::create([
            'user_id' => $usuario->id,
            'book_id' => $libro->id,
            'rating' => 5,
            'body' => 'reseña visible para nadie',
        ]);

        Comment::create([
            'user_id' => $usuario->id,
            'commentable_type' => Book::class,
            'commentable_id' => $libro->id,
            'body' => 'comentario visible para nadie',
        ]);

        AffiliateLink::create([
            'book_id' => $libro->id,
            'vendor' => 'amazon',
            'url' => 'https://example.test/x',
            'is_active' => true,
        ]);
    }

    /**
     * Cada estado no público, contra cada endpoint satélite.
     *
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function estadosNoPublicos(): array
    {
        return [
            'despublicado' => [['is_published' => false]],
            'oculto por moderación' => [['is_hidden' => true]],
        ];
    }

    /**
     * @dataProvider estadosNoPublicos
     */
    public function test_reviews_of_a_non_public_book_are_not_served(array $estado): void
    {
        $libro = $this->libro('no-publico', $estado);
        $this->conContenido($libro);

        $this->getJson('/api/books/no-publico/reviews')->assertNotFound();
    }

    /**
     * @dataProvider estadosNoPublicos
     */
    public function test_comments_of_a_non_public_book_are_not_served(array $estado): void
    {
        $libro = $this->libro('no-publico', $estado);
        $this->conContenido($libro);

        $this->getJson('/api/books/no-publico/comments')->assertNotFound();
    }

    /**
     * @dataProvider estadosNoPublicos
     */
    public function test_affiliate_links_of_a_non_public_book_are_not_served(array $estado): void
    {
        $libro = $this->libro('no-publico', $estado);
        $this->conContenido($libro);

        $this->getJson('/api/books/no-publico/affiliate-links')->assertNotFound();
    }

    /** Un libro eliminado lógicamente tampoco puede servir sus satélites. */
    public function test_a_soft_deleted_book_serves_nothing(): void
    {
        $libro = $this->libro('borrado');
        $this->conContenido($libro);
        $libro->delete();

        $this->getJson('/api/books/borrado/reviews')->assertNotFound();
        $this->getJson('/api/books/borrado/comments')->assertNotFound();
        $this->getJson('/api/books/borrado/affiliate-links')->assertNotFound();
    }

    /**
     * El punto fino: oculto e inexistente deben ser INDISTINGUIBLES. Si el
     * oculto devolviera 200 (o un 403), se podría confirmar su existencia.
     */
    public function test_a_hidden_book_is_indistinguishable_from_a_missing_one(): void
    {
        $this->conContenido($this->libro('existe-pero-oculto', ['is_hidden' => true]));

        foreach (['reviews', 'comments', 'affiliate-links'] as $sufijo) {
            $oculto = $this->getJson("/api/books/existe-pero-oculto/{$sufijo}");
            $inexistente = $this->getJson("/api/books/no-existe-jamas/{$sufijo}");

            $this->assertSame($inexistente->status(), $oculto->status(),
                "{$sufijo}: el oculto y el inexistente deben devolver el mismo código.");
            $this->assertSame(404, $oculto->status());
        }
    }

    // ═══════════════ No romper lo legítimo ═══════════════

    public function test_a_public_book_still_serves_its_satellites(): void
    {
        $libro = $this->libro('publico');
        $this->conContenido($libro);

        $this->getJson('/api/books/publico/reviews')->assertOk();
        $this->getJson('/api/books/publico/comments')->assertOk();
        $this->getJson('/api/books/publico/affiliate-links')->assertOk();
    }

    public function test_a_public_book_still_exposes_its_content(): void
    {
        $libro = $this->libro('publico');
        $this->conContenido($libro);

        $this->assertNotEmpty($this->getJson('/api/books/publico/reviews')->json('data'));
        $this->assertNotEmpty($this->getJson('/api/books/publico/comments')->json('data'));
    }
}
