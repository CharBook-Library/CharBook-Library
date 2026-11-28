<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Criterio de salida de F11: «caché con invalidación correcta» y «pruebas de
 * caché/ETag (hit/miss + invalidación)».
 *
 * Se implementó caché de VALIDACIÓN (ETag + If-None-Match → 304), no un almacén
 * de respuestas: el ETag deriva del contenido, así que la invalidación ocurre
 * sola cuando la respuesta cambia. No existe ventana de datos viejos, que es el
 * riesgo que el propio roadmap señala.
 */
class CatalogETagTest extends TestCase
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

    private function etagDe(string $url): string
    {
        $respuesta = $this->getJson($url)->assertOk();
        $etag = $respuesta->headers->get('ETag');

        $this->assertNotNull($etag, "La respuesta de {$url} no trae ETag.");

        return $etag;
    }

    // ═══════════════ miss / hit ═══════════════

    public function test_a_first_request_is_a_miss_and_carries_an_etag(): void
    {
        $this->libro('uno');

        $respuesta = $this->getJson('/api/books')->assertOk();

        $this->assertNotNull($respuesta->headers->get('ETag'));
        $this->assertStringContainsString('no-cache', $respuesta->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $respuesta->headers->get('Cache-Control'),
            'Una misma URL puede variar por espectador: ninguna caché compartida debe guardarla.');
        $this->assertNotEmpty($respuesta->json('data'));
    }

    public function test_the_same_content_returns_304_with_an_empty_body(): void
    {
        $this->libro('uno');
        $etag = $this->etagDe('/api/books');

        $segunda = $this->getJson('/api/books', ['If-None-Match' => $etag]);

        $segunda->assertStatus(304);
        $this->assertSame('', $segunda->getContent(), 'Un 304 no lleva cuerpo.');
    }

    public function test_a_weak_validator_is_accepted(): void
    {
        $this->libro('uno');
        $etag = $this->etagDe('/api/books');

        $this->getJson('/api/books', ['If-None-Match' => 'W/'.$etag])->assertStatus(304);
    }

    public function test_a_list_of_validators_is_accepted(): void
    {
        $this->libro('uno');
        $etag = $this->etagDe('/api/books');

        $this->getJson('/api/books', ['If-None-Match' => '"otro", '.$etag])->assertStatus(304);
    }

    public function test_a_stale_validator_gets_the_full_response(): void
    {
        $this->libro('uno');

        $respuesta = $this->getJson('/api/books', ['If-None-Match' => '"hash-viejo"']);

        $respuesta->assertOk();
        $this->assertNotEmpty($respuesta->json('data'));
    }

    // ═══════════════ Invalidación ═══════════════

    public function test_publishing_a_new_book_invalidates_the_validator(): void
    {
        $this->libro('uno');
        $antes = $this->etagDe('/api/books');

        $this->libro('dos');
        $despues = $this->etagDe('/api/books');

        $this->assertNotSame($antes, $despues, 'Publicar debe cambiar el ETag.');
        $this->getJson('/api/books', ['If-None-Match' => $antes])->assertOk();
    }

    public function test_hiding_a_book_invalidates_the_validator(): void
    {
        $libro = $this->libro('uno');
        $this->libro('dos');
        $antes = $this->etagDe('/api/books');

        $libro->forceFill(['is_hidden' => true])->save();
        $despues = $this->etagDe('/api/books');

        $this->assertNotSame($antes, $despues, 'Ocultar debe cambiar el ETag.');
        $this->getJson('/api/books', ['If-None-Match' => $antes])->assertOk();
    }

    public function test_editing_a_title_invalidates_the_validator(): void
    {
        $libro = $this->libro('uno');
        $antes = $this->etagDe('/api/books');

        $libro->forceFill(['title' => 'Título distinto'])->save();

        $this->assertNotSame($antes, $this->etagDe('/api/books'));
    }

    // ═══════════════ Claves distintas ═══════════════

    public function test_different_pages_and_filters_get_different_validators(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->libro("obra-{$i}");
        }

        $pagina1 = $this->etagDe('/api/books?per_page=2&page=1');
        $pagina2 = $this->etagDe('/api/books?per_page=2&page=2');
        $otroTamano = $this->etagDe('/api/books?per_page=3');

        $this->assertNotSame($pagina1, $pagina2, 'Páginas distintas → validadores distintos.');
        $this->assertNotSame($pagina1, $otroTamano, 'per_page distinto → validador distinto.');

        // Y el validador de una página no sirve para otra.
        $this->getJson('/api/books?per_page=2&page=2', ['If-None-Match' => $pagina1])->assertOk();
    }

    public function test_different_endpoints_get_different_validators(): void
    {
        $this->libro('uno', ['is_featured' => true]);

        $this->assertNotSame(
            $this->etagDe('/api/books'),
            $this->etagDe('/api/books/featured'),
        );
    }

    // ═══════════════ Sin efectos colaterales ═══════════════

    public function test_a_404_is_never_validated(): void
    {
        $respuesta = $this->getJson('/api/books/no-existe');

        $respuesta->assertNotFound();
        $this->assertNull($respuesta->headers->get('ETag'),
            'Un error no puede quedar cacheado ni validado.');
    }
}
