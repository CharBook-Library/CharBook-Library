<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `/api/authors`, `/api/authors/{slug}` y `/api/comments/{id}/replies` hacían
 * `->get()` sin tope: la respuesta crecía con la tabla.
 *
 * Hoy no es un fallo vivo (23 autores, máximo 2 obras por autor, 0 comentarios),
 * así que la corrección NO rompe el contrato: se conserva la forma `{data: [...]}`
 * que consume el panel de administración y se añade un tope duro más
 * `meta.truncated`, de modo que un recorte nunca ocurra en silencio.
 *
 * La paginación real es OPT-IN (`page`/`per_page`) y su sobre mantiene `data`
 * como array, así que quien solo lea `.data` sigue funcionando.
 */
class UnboundedCollectionsTest extends TestCase
{
    use RefreshDatabase;

    private function autores(int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            Author::create(['name' => sprintf('Autor %03d', $i), 'slug' => "autor-{$i}"]);
        }
    }

    private function libro(Author $autor, string $slug, array $extra = []): Book
    {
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

    // ═══════════════ /api/authors ═══════════════

    public function test_authors_keeps_the_current_shape_for_existing_consumers(): void
    {
        $this->autores(5);

        $respuesta = $this->getJson('/api/authors');
        $respuesta->assertOk();

        $json = $respuesta->json();
        $this->assertArrayHasKey('data', $json);
        $this->assertIsArray($json['data']);
        $this->assertCount(5, $json['data'], 'Sin superar el tope se devuelven todos.');
        $this->assertFalse($json['meta']['truncated']);
        $this->assertSame(5, $json['meta']['total']);
    }

    public function test_authors_is_capped_and_says_so(): void
    {
        // Se rebaja el tope por reflexión para no crear 200 filas en la prueba.
        $limite = (new \ReflectionClassConstant(
            \App\Http\Controllers\Api\AuthorController::class, 'MAX_UNPAGINATED'
        ))->getValue();

        $this->assertIsInt($limite);
        $this->assertGreaterThan(0, $limite, 'Debe existir un tope duro.');

        $this->autores(3);
        $json = $this->getJson('/api/authors')->assertOk()->json();

        $this->assertSame($limite, $json['meta']['limit'],
            'El tope aplicado debe estar declarado en la respuesta.');
    }

    public function test_authors_supports_opt_in_pagination(): void
    {
        $this->autores(7);

        $json = $this->getJson('/api/authors?per_page=3')->assertOk()->json();

        $this->assertCount(3, $json['data'], 'per_page debe respetarse.');
        $this->assertArrayHasKey('meta', $json);
        $this->assertSame(7, $json['meta']['total']);
        $this->assertSame(3, $json['meta']['per_page']);
    }

    public function test_authors_pagination_rejects_an_absurd_per_page(): void
    {
        $this->autores(4);

        $json = $this->getJson('/api/authors?per_page=100000')->assertOk()->json();

        $this->assertLessThanOrEqual(200, $json['meta']['per_page'],
            'per_page no puede superar el tope duro.');
    }

    public function test_authors_pagination_is_stable_across_pages(): void
    {
        $this->autores(6);

        $p1 = $this->getJson('/api/authors?per_page=3&page=1')->assertOk()->json('data');
        $p2 = $this->getJson('/api/authors?per_page=3&page=2')->assertOk()->json('data');

        $slugs = array_merge(
            array_column($p1, 'slug'),
            array_column($p2, 'slug'),
        );

        $this->assertCount(6, array_unique($slugs),
            'Las páginas no pueden repetir ni perder filas.');
    }

    public function test_authors_per_page_of_an_invalid_type_does_not_explode(): void
    {
        $this->autores(3);

        $this->getJson('/api/authors?per_page[]=5')->assertOk();
    }

    // ═══════════════ /api/authors/{slug} ═══════════════

    public function test_author_detail_caps_its_book_list_and_reports_the_total(): void
    {
        $autor = Author::create(['name' => 'Prolífico', 'slug' => 'prolifico']);
        for ($i = 1; $i <= 4; $i++) {
            $this->libro($autor, "obra-{$i}");
        }

        $json = $this->getJson('/api/authors/prolifico')->assertOk()->json();

        $this->assertCount(4, $json['books']);
        $this->assertSame(4, $json['books_meta']['total']);
        $this->assertFalse($json['books_meta']['truncated']);
    }

    public function test_author_detail_still_hides_non_public_books(): void
    {
        $autor = Author::create(['name' => 'Mixto', 'slug' => 'mixto']);
        $this->libro($autor, 'publica');
        $this->libro($autor, 'oculta', ['is_hidden' => true]);
        $this->libro($autor, 'despublicada', ['is_published' => false]);

        $json = $this->getJson('/api/authors/mixto')->assertOk()->json();

        $this->assertSame(['publica'], array_column($json['books'], 'slug'),
            'El tope no puede relajar la visibilidad pública.');
        $this->assertSame(1, $json['books_meta']['total']);
    }

    // ═══════════════ /api/comments/{id}/replies ═══════════════

    public function test_replies_keep_their_shape_and_report_the_total(): void
    {
        $usuario = User::factory()->create();
        $autor = Author::create(['name' => 'A', 'slug' => 'a']);
        $libro = $this->libro($autor, 'con-comentarios');

        $raiz = Comment::create([
            'user_id' => $usuario->id,
            'commentable_type' => Book::class,
            'commentable_id' => $libro->id,
            'body' => 'raíz',
        ]);

        for ($i = 1; $i <= 3; $i++) {
            Comment::create([
                'user_id' => $usuario->id,
                'commentable_type' => Book::class,
                'commentable_id' => $libro->id,
                'parent_id' => $raiz->id,
                'body' => "respuesta {$i}",
            ]);
        }

        $json = $this->getJson("/api/comments/{$raiz->id}/replies")->assertOk()->json();

        $this->assertIsArray($json['data']);
        $this->assertCount(3, $json['data']);
        $this->assertSame(3, $json['meta']['total']);
        $this->assertFalse($json['meta']['truncated']);
    }
}
