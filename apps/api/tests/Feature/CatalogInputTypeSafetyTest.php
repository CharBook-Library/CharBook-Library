<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Los endpoints públicos de catálogo hacían `(string) $request->input('search')`.
 * Con `?search[]=x` eso es un `Array to string conversion`, que Laravel convierte
 * en `ErrorException` → 500 público, sin autenticación y trivial de disparar.
 *
 * `normalizePerPage()` ya estaba blindado contra el mismo patrón; estas pruebas
 * extienden esa política a TODOS los parámetros de texto y filtro del catálogo.
 *
 * Regla: un tipo inesperado nunca puede reventar. O se ignora (comportamiento
 * público seguro) o se rechaza, pero jamás 500.
 */
class CatalogInputTypeSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $autor = Author::firstOrCreate(['name' => 'Autor QA'], ['slug' => 'autor-qa']);

        Book::create([
            'title' => 'Cien años de soledad',
            'slug' => 'cien-anos-de-soledad',
            'description' => 'x',
            'author_id' => $autor->id,
            'file_type' => 'epub',
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'is_hidden' => false,
        ]);
    }

    /**
     * Cada caso es un parámetro de tipo inesperado sobre un endpoint público.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function parametrosHostiles(): array
    {
        $casos = [];

        foreach (['/api/books', '/api/books/search-instant'] as $ruta) {
            $etiqueta = str_contains($ruta, 'instant') ? 'search-instant' : 'index';

            $casos["{$etiqueta}: search[] array"] = [$ruta, 'search[]=x'];
            $casos["{$etiqueta}: q[] array"] = [$ruta, 'q[]=x'];
            $casos["{$etiqueta}: search array anidado"] = [$ruta, 'search[a][b]=x'];
            $casos["{$etiqueta}: category[] array"] = [$ruta, 'category[]=clasicos'];
            $casos["{$etiqueta}: author[] array"] = [$ruta, 'author[]=autor-qa'];
            $casos["{$etiqueta}: language[] array"] = [$ruta, 'language[]=es'];
            $casos["{$etiqueta}: access_type[] array"] = [$ruta, 'access_type[]=free'];
            $casos["{$etiqueta}: sort[] array"] = [$ruta, 'sort[]=recent'];
            $casos["{$etiqueta}: combinado"] = [$ruta, 'search[]=a&category[]=b&author[]=c'];
        }

        return $casos;
    }

    /**
     * @dataProvider parametrosHostiles
     */
    public function test_hostile_parameter_types_never_produce_a_server_error(string $ruta, string $query): void
    {
        $respuesta = $this->getJson($ruta.'?'.$query);

        $this->assertNotSame(500, $respuesta->status(),
            "{$ruta}?{$query} devolvió 500.");
        $this->assertContains($respuesta->status(), [200, 422],
            "{$ruta}?{$query} devolvió {$respuesta->status()}; se esperaba 200 o 422.");
    }

    // ═══════════════ La búsqueda normal no se rompe ═══════════════

    public function test_a_normal_search_still_works(): void
    {
        $respuesta = $this->getJson('/api/books?search=soledad');
        $respuesta->assertOk();

        $slugs = array_map(fn (array $b) => $b['slug'], $respuesta->json('data'));
        $this->assertContains('cien-anos-de-soledad', $slugs);
    }

    public function test_search_instant_still_works(): void
    {
        $respuesta = $this->getJson('/api/books/search-instant?q=soledad');
        $respuesta->assertOk();

        $this->assertNotEmpty($respuesta->json('data'));
    }

    public function test_an_empty_search_still_returns_the_catalogue(): void
    {
        $respuesta = $this->getJson('/api/books');
        $respuesta->assertOk();

        $this->assertNotEmpty($respuesta->json('data'));
    }

    /** Un array donde se espera texto se ignora: se comporta como si no viniera. */
    public function test_an_array_search_behaves_like_no_search_at_all(): void
    {
        $conArray = $this->getJson('/api/books?search[]=zzz');
        $sinNada = $this->getJson('/api/books');

        $conArray->assertOk();
        $this->assertSame(
            array_map(fn (array $b) => $b['slug'], $sinNada->json('data')),
            array_map(fn (array $b) => $b['slug'], $conArray->json('data')),
            'Un search inválido no debe filtrar nada ni reventar.',
        );
    }

    /** La búsqueda pública de lectores tenía exactamente el mismo patrón. */
    public function test_reader_search_survives_an_array_term(): void
    {
        $respuesta = $this->getJson('/api/users/search?q[]=x');

        $this->assertNotSame(500, $respuesta->status(), '/api/users/search?q[]=x devolvió 500.');
        $respuesta->assertOk();
        $this->assertSame([], $respuesta->json('data'),
            'Un término inválido se trata como término ausente.');
    }

    /** Un filtro con tipo inválido tampoco puede colarse como filtro real. */
    public function test_an_array_filter_does_not_silently_filter(): void
    {
        $respuesta = $this->getJson('/api/books?category[]=inexistente');
        $respuesta->assertOk();

        $this->assertNotEmpty($respuesta->json('data'),
            'Un filtro inválido se ignora; no debe vaciar el catálogo por accidente.');
    }
}
