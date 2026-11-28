<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Tests\TestCase;

/**
 * `categories()->sync()` no dispara eventos de modelo, así que Scout nunca
 * reindexa: el documento se quedaba con las categorías que hubiera al guardar
 * —vacías si el libro se acababa de crear—.
 *
 * El síntoma en producción era contradictorio: `?search=x&category=y` devolvía
 * vacío (rama Meilisearch, que filtra por `category_slugs` del documento)
 * mientras `?category=y` sin término sí encontraba el libro (rama SQL, que hace
 * `whereHas` contra la tabla pivote).
 *
 * Estas pruebas espían lo que REALMENTE llega al motor de búsqueda, en vez de
 * confiar en el estado de PostgreSQL.
 */
class BookSearchIndexCategoriesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string,mixed>> */
    private array $indexados = [];

    /** @var list<string> */
    private array $retirados = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexados = [];
        $this->retirados = [];

        // Se mockea la CLASE abstracta, nunca una instancia: mockear un mock
        // genera nombres de clase recursivos y PHP revienta al redeclararlos.
        $motor = \Mockery::mock(Engine::class);
        $motor->shouldReceive('update')->andReturnUsing(function ($modelos): void {
            foreach ($modelos as $m) {
                $this->indexados[] = $m->toSearchableArray();
            }
        });
        $motor->shouldReceive('delete')->andReturnUsing(function ($modelos): void {
            foreach ($modelos as $m) {
                $this->retirados[] = $m->slug;
            }
        });
        $motor->shouldIgnoreMissing();

        $this->app->make(EngineManager::class)->extend('espia', fn () => $motor);
        config(['scout.driver' => 'espia']);
    }

    /** @param  list<string>  $slugs */
    private function categorias(array $slugs): array
    {
        return array_map(
            fn (string $s) => Category::firstOrCreate(['name' => ucfirst($s)], ['slug' => $s])->id,
            $slugs,
        );
    }

    private function autor(): Author
    {
        return Author::firstOrCreate(['name' => 'Autor QA'], ['slug' => 'autor-qa']);
    }

    /** @param  array<string,mixed>  $extra */
    private function libro(array $extra = []): Book
    {
        return Book::create(array_merge([
            'title' => 'Obra QA',
            'slug' => 'obra-qa',
            'description' => 'x',
            'author_id' => $this->autor()->id,
            'file_type' => 'epub',
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'is_hidden' => false,
        ], $extra));
    }

    /** El último documento enviado al motor es el que queda vivo en el índice. */
    private function ultimoIndexado(): array
    {
        $this->assertNotEmpty($this->indexados, 'No se envió ningún documento al índice.');

        return $this->indexados[count($this->indexados) - 1];
    }

    // ═══════════════ El fallo que motivó la corrección ═══════════════

    public function test_a_new_book_reaches_the_index_with_its_categories(): void
    {
        $libro = $this->libro();
        $libro->syncCategoriesAndReindex($this->categorias(['clasicos', 'aventura']));

        $doc = $this->ultimoIndexado();

        sort($doc['category_slugs']);
        $this->assertSame(['aventura', 'clasicos'], $doc['category_slugs'],
            'El documento debe llevar las categorías, no un array vacío.');
        $this->assertNotEmpty($doc['category_names']);
    }

    /**
     * La trampa: tras `create()` la relación queda CACHEADA VACÍA en la instancia.
     * Un `loadMissing()` no la refresca, así que un reindexado ingenuo volvería a
     * enviar `[]`. Esta prueba fija que la corrección usa `load()`.
     */
    public function test_the_cached_empty_relation_does_not_survive_the_reindex(): void
    {
        $libro = $this->libro();

        // Se fuerza el estado que provoca el bug: relación cargada y vacía.
        $libro->load('categories');
        $this->assertTrue($libro->relationLoaded('categories'));
        $this->assertCount(0, $libro->categories);

        $libro->syncCategoriesAndReindex($this->categorias(['terror']));

        $this->assertSame(['terror'], $this->ultimoIndexado()['category_slugs'],
            'Si se usara loadMissing(), aquí llegaría un array vacío.');
    }

    // ═══════════════ La guarda de visibilidad ═══════════════

    public function test_a_hidden_book_is_removed_from_the_index_instead_of_indexed(): void
    {
        $libro = $this->libro(['is_published' => false, 'is_hidden' => true]);
        $this->indexados = [];
        $this->retirados = [];

        $libro->syncCategoriesAndReindex($this->categorias(['clasicos']));

        $this->assertSame([], $this->indexados,
            'Un libro en cuarentena NUNCA debe indexarse, ni siquiera con categorías correctas.');
        $this->assertContains('obra-qa', $this->retirados,
            'Debe retirarse explícitamente del índice.');
    }

    public function test_an_unpublished_book_is_not_indexed(): void
    {
        $libro = $this->libro(['is_published' => false]);
        $this->indexados = [];

        $libro->syncCategoriesAndReindex($this->categorias(['clasicos']));

        $this->assertSame([], $this->indexados);
    }

    // ═══════════════ Actualización de categorías ═══════════════

    public function test_changing_categories_replaces_them_in_the_index(): void
    {
        $libro = $this->libro();
        $libro->syncCategoriesAndReindex($this->categorias(['clasicos']));
        $this->assertSame(['clasicos'], $this->ultimoIndexado()['category_slugs']);

        // Se cambia por completo el conjunto de categorías.
        $libro->syncCategoriesAndReindex($this->categorias(['poesia']));

        $this->assertSame(['poesia'], $this->ultimoIndexado()['category_slugs'],
            'El índice debe reflejar el conjunto NUEVO, no acumular el anterior.');
    }

    public function test_clearing_categories_leaves_the_index_consistent(): void
    {
        $libro = $this->libro();
        $libro->syncCategoriesAndReindex($this->categorias(['clasicos']));

        $libro->syncCategoriesAndReindex([]);

        $this->assertSame([], $this->ultimoIndexado()['category_slugs']);
        $this->assertSame(0, $libro->fresh()->categories()->count(),
            'La base y el índice deben coincidir.');
    }

    // ═══════════════ Coherencia entre las dos ramas de búsqueda ═══════════════

    /**
     * El síntoma original: la rama SQL (`whereHas` sobre la pivote) y la rama
     * Meilisearch (`category_slugs` del documento) daban respuestas distintas
     * para el mismo filtro.
     */
    public function test_the_indexed_slugs_match_the_pivot_table(): void
    {
        $libro = $this->libro();
        $libro->syncCategoriesAndReindex($this->categorias(['clasicos', 'terror', 'misterio']));

        $enBase = $libro->fresh()->categories->pluck('slug')->sort()->values()->all();
        $enIndice = $this->ultimoIndexado()['category_slugs'];
        sort($enIndice);

        $this->assertSame($enBase, $enIndice,
            'Lo indexado debe ser exactamente lo que dice la tabla pivote.');
    }
}
