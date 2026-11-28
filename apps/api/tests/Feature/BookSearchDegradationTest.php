<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Laravel\Scout\Builder as ScoutBuilder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\CommunicationException;
use Meilisearch\Exceptions\TimeOutException;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Degradación segura de la búsqueda de libros:
 *  - solo una indisponibilidad REAL del motor (red/timeout/5xx) cae a SQL;
 *  - cualquier otro error (4xx, DB, programación) se propaga;
 *  - ambas ramas (motor y fallback) respetan la visibilidad pública canónica;
 *  - per_page se normaliza de forma determinista.
 *
 * Hermético: sin Meilisearch real. "Motor disponible" = driver collection.
 */
class BookSearchDegradationTest extends TestCase
{
    use RefreshDatabase;

    // ─────────────── motores de prueba ───────────────

    /** Registra un engine de Scout que lanza $e al buscar/paginar. */
    private function useThrowingEngine(\Throwable $e): void
    {
        app(EngineManager::class)->extend('throwing', fn () => new class($e) extends NullEngine
        {
            public function __construct(private \Throwable $e) {}

            public function search(ScoutBuilder $builder)
            {
                throw $this->e;
            }

            public function paginate(ScoutBuilder $builder, $perPage, $page)
            {
                throw $this->e;
            }
        });
        Config::set('scout.driver', 'throwing');
    }

    /** Indisponibilidad real del motor (red/conexión) → dispara el fallback. */
    private function breakSearchEngine(): void
    {
        $this->useThrowingEngine(new CommunicationException('engine down'));
    }

    /**
     * Simula un índice DESINCRONIZADO: el motor devuelve estos IDs (aunque estén
     * ocultos/despublicados/borrados) y la hidratación con ->query() debe filtrarlos.
     */
    private function useStaleIndexEngine(array $ids): void
    {
        app(EngineManager::class)->extend('stale', fn () => new class($ids) extends NullEngine
        {
            public function __construct(private array $ids) {}

            public function search(ScoutBuilder $builder)
            {
                return ['ids' => $this->ids];
            }

            public function paginate(ScoutBuilder $builder, $perPage, $page)
            {
                return ['ids' => $this->ids];
            }

            public function map(ScoutBuilder $builder, $results, $model)
            {
                $ids = $results['ids'] ?? [];
                if (empty($ids)) {
                    return EloquentCollection::make();
                }

                // Aplica el queryCallback de ->query() (visibilidad pública).
                return $model->getScoutModelsByIds($builder, $ids);
            }

            public function mapIds($results)
            {
                return BaseCollection::make($results['ids'] ?? []);
            }

            public function getTotalCount($results)
            {
                return count($results['ids'] ?? []);
            }
        });
        Config::set('scout.driver', 'stale');
    }

    private function publishedBook(string $title, array $attrs = []): Book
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

    // ─────────────── Motor disponible ───────────────

    public function test_engine_available_returns_matching_results(): void
    {
        $book = $this->publishedBook('Zorro Rojo');
        $this->publishedBook('Gato Azul');

        $data = $this->getJson('/api/books?search=Zorro')->assertOk()->json('data');

        $this->assertContains($book->id, $this->ids($data));
    }

    public function test_engine_available_does_not_execute_fallback(): void
    {
        Log::spy();
        $this->publishedBook('Zorro Rojo');

        $this->getJson('/api/books?search=Zorro')->assertOk();

        // Con el motor disponible NUNCA se registra la advertencia de indisponibilidad.
        Log::shouldNotHaveReceived('warning');
    }

    // ─────────────── Clasificación: solo indisponibilidad real degrada ───────────────

    public function test_communication_exception_triggers_fallback_with_safe_log(): void
    {
        Log::spy();
        $this->useThrowingEngine(new CommunicationException('connection refused'));
        $book = $this->publishedBook('Zorro Rojo');

        $data = $this->getJson('/api/books?search=Zorro')->assertOk()->json('data');
        $this->assertContains($book->id, $this->ids($data));

        Log::shouldHaveReceived('warning')
            ->withArgs(function ($message, $context = []) {
                return $message === 'Book search engine unavailable; falling back to SQL.'
                    && ($context['engine_exception'] ?? null) === CommunicationException::class
                    && array_keys($context) === ['engine_exception'];
            })
            ->atLeast()->once();
    }

    public function test_timeout_exception_triggers_fallback(): void
    {
        $this->useThrowingEngine(new TimeOutException('timed out'));
        $book = $this->publishedBook('Zorro Rojo');

        $data = $this->getJson('/api/books?search=Zorro')->assertOk()->json('data');
        $this->assertContains($book->id, $this->ids($data));
    }

    public function test_server_error_5xx_triggers_fallback(): void
    {
        $this->useThrowingEngine(new ApiException(new PsrResponse(503), []));
        $book = $this->publishedBook('Zorro Rojo');

        $this->getJson('/api/books?search=Zorro')->assertOk();
        $this->assertContains($book->id, $this->ids($this->getJson('/api/books?search=Zorro')->json('data')));
    }

    public function test_client_error_4xx_propagates_and_is_not_fallback(): void
    {
        Log::spy();
        $this->useThrowingEngine(new ApiException(new PsrResponse(400), []));
        $this->publishedBook('Zorro Rojo');
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/api/books?search=Zorro');
            $this->fail('Un 4xx del motor debe propagarse, no degradar.');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->httpStatus);
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_type_error_propagates_and_is_not_fallback(): void
    {
        Log::spy();
        $this->useThrowingEngine(new \TypeError('programming error'));
        $this->publishedBook('Zorro Rojo');
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/api/books?search=Zorro');
            $this->fail('Un TypeError debe propagarse, no degradar.');
        } catch (\TypeError $e) {
            $this->assertSame('programming error', $e->getMessage());
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_generic_runtime_exception_propagates_and_is_not_fallback(): void
    {
        $this->useThrowingEngine(new \RuntimeException('unknown'));
        $this->publishedBook('Zorro Rojo');
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/api/books?search=Zorro');
            $this->fail('Una RuntimeException no reconocida debe propagarse.');
        } catch (\RuntimeException $e) {
            $this->assertSame('unknown', $e->getMessage());
        }
    }

    public function test_database_query_exception_propagates_and_is_not_fallback(): void
    {
        $this->useThrowingEngine(new QueryException('sqlite', 'select 1', [], new \Exception('db failure')));
        $this->publishedBook('Zorro Rojo');
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/api/books?search=Zorro');
            $this->fail('Un QueryException (DB/hidratación) debe propagarse.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('db failure', $e->getMessage());
        }
    }

    public function test_direct_network_exception_triggers_fallback(): void
    {
        $network = new class('connection refused') extends \RuntimeException implements NetworkExceptionInterface
        {
            public function getRequest(): RequestInterface
            {
                return new PsrRequest('GET', 'http://localhost:7700');
            }
        };
        $this->useThrowingEngine($network);
        $book = $this->publishedBook('Zorro Rojo');

        $data = $this->getJson('/api/books?search=Zorro')->assertOk()->json('data');
        $this->assertContains($book->id, $this->ids($data));
    }

    public function test_pdo_exception_propagates_and_is_not_fallback(): void
    {
        Log::spy();
        $this->useThrowingEngine(new \PDOException('SQLSTATE connection lost'));
        $this->publishedBook('Zorro Rojo');
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/api/books?search=Zorro');
            $this->fail('Un PDOException debe propagarse.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('SQLSTATE', $e->getMessage());
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_error_propagates_and_is_not_fallback(): void
    {
        $this->useThrowingEngine(new \Error('fatal engine bug'));
        $this->publishedBook('Zorro Rojo');
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/api/books?search=Zorro');
            $this->fail('Un Error debe propagarse, no degradar.');
        } catch (\Error $e) {
            $this->assertSame('fatal engine bug', $e->getMessage());
        }
    }

    public function test_wrapped_communication_exception_in_previous_triggers_fallback(): void
    {
        // Excepción externa genérica con CommunicationException como causa.
        $wrapped = new \RuntimeException('wrapper', 0, new CommunicationException('down'));
        $this->useThrowingEngine($wrapped);
        $book = $this->publishedBook('Zorro Rojo');

        $data = $this->getJson('/api/books?search=Zorro')->assertOk()->json('data');
        $this->assertContains($book->id, $this->ids($data));
    }

    public function test_wrapped_unrecognized_cause_propagates(): void
    {
        // Excepción externa genérica SIN causa reconocida → se re-lanza.
        $wrapped = new \RuntimeException('wrapper', 0, new \LogicException('unrelated'));
        $this->useThrowingEngine($wrapped);
        $this->publishedBook('Zorro Rojo');
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/api/books?search=Zorro');
            $this->fail('Una cadena sin causa reconocida debe propagarse.');
        } catch (\RuntimeException $e) {
            $this->assertSame('wrapper', $e->getMessage());
        }
    }

    public function test_fallback_preserves_access_type_filter(): void
    {
        $this->breakSearchEngine();
        $free = $this->publishedBook('Zorro Gratis', ['access_type' => 'free']);
        $paid = $this->publishedBook('Zorro Premium', ['access_type' => 'premium']);

        $ids = $this->ids($this->getJson('/api/books?search=Zorro&access_type=free')->assertOk()->json('data'));

        $this->assertContains($free->id, $ids);
        $this->assertNotContains($paid->id, $ids, 'El filtro access_type debe conservarse en el fallback.');
    }

    // ─────────────── shouldBeSearchable (política indexable directa) ───────────────

    public function test_should_be_searchable_reflects_public_policy(): void
    {
        $this->assertTrue($this->publishedBook('Visible')->shouldBeSearchable());
        $this->assertFalse($this->publishedBook('Oculto', ['is_hidden' => true])->shouldBeSearchable());
        $this->assertFalse($this->publishedBook('Borrador', ['is_published' => false])->shouldBeSearchable());

        $deleted = $this->publishedBook('Borrado');
        $deleted->delete();
        $this->assertTrue($deleted->trashed());
        $this->assertFalse($deleted->shouldBeSearchable(), 'Un soft-deleted no debe indexarse.');

        // Restaurar (publicado + visible) vuelve a producir el resultado correcto.
        $deleted->restore();
        $this->assertFalse($deleted->trashed());
        $this->assertTrue($deleted->shouldBeSearchable());
    }

    // ─────────────── Visibilidad pública en AMBAS ramas ───────────────

    /** Rama disponible (collection): shouldBeSearchable + SoftDeletes excluyen. */
    public function test_engine_available_hides_non_public_books(): void
    {
        $visible = $this->publishedBook('Zorro Visible');
        $draft = $this->publishedBook('Zorro Borrador', ['is_published' => false]);
        $hidden = $this->publishedBook('Zorro Oculto', ['is_hidden' => true]);
        $deleted = $this->publishedBook('Zorro Borrado');
        $deleted->delete();

        $ids = $this->ids($this->getJson('/api/books?search=Zorro')->assertOk()->json('data'));

        $this->assertSame([$visible->id], $ids, 'Solo el publicado y visible.');
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($draft->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    /** Rama disponible con índice STALE: ->query() filtra ocultos en la hidratación. */
    public function test_stale_index_hydration_filters_hidden_books(): void
    {
        $visible = $this->publishedBook('Zorro Visible');
        $hidden = $this->publishedBook('Zorro Oculto', ['is_hidden' => true]);
        $draft = $this->publishedBook('Zorro Borrador', ['is_published' => false]);
        $deleted = $this->publishedBook('Zorro Borrado');
        $deleted->delete();

        // El "índice" devuelve TODOS los IDs (incluidos los no públicos).
        $this->useStaleIndexEngine([$visible->id, $hidden->id, $draft->id, $deleted->id]);

        $ids = $this->ids($this->getJson('/api/books?search=Zorro')->assertOk()->json('data'));

        $this->assertContains($visible->id, $ids);
        $this->assertNotContains($hidden->id, $ids, 'La hidratación ->query() debe excluir ocultos.');
        $this->assertNotContains($draft->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    /** Rama fallback (motor caído): publiclyVisible excluye no públicos. */
    public function test_fallback_hides_non_public_books(): void
    {
        $this->breakSearchEngine();
        $visible = $this->publishedBook('Zorro Visible');
        $hidden = $this->publishedBook('Zorro Oculto', ['is_hidden' => true]);
        $draft = $this->publishedBook('Zorro Borrador', ['is_published' => false]);
        $deleted = $this->publishedBook('Zorro Borrado');
        $deleted->delete();

        $ids = $this->ids($this->getJson('/api/books?search=Zorro')->assertOk()->json('data'));

        $this->assertSame([$visible->id], $ids);
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($draft->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    public function test_search_instant_hides_hidden_books_in_both_branches(): void
    {
        $visible = $this->publishedBook('Zorro Visible');
        $hidden = $this->publishedBook('Zorro Oculto', ['is_hidden' => true]);

        // Rama disponible.
        $ids = $this->ids($this->getJson('/api/books/search-instant?q=Zorro')->assertOk()->json('data'));
        $this->assertContains($visible->id, $ids);
        $this->assertNotContains($hidden->id, $ids);

        // Rama fallback.
        $this->breakSearchEngine();
        $ids = $this->ids($this->getJson('/api/books/search-instant?q=Zorro')->assertOk()->json('data'));
        $this->assertContains($visible->id, $ids);
        $this->assertNotContains($hidden->id, $ids);
    }

    public function test_hidden_book_metadata_is_not_exposed(): void
    {
        $this->breakSearchEngine();
        $hidden = $this->publishedBook('Zorro Secreto Oculto', ['is_hidden' => true, 'slug' => 'zorro-secreto-oculto']);

        $this->getJson('/api/books?search=Zorro')
            ->assertOk()
            ->assertJsonMissing(['id' => $hidden->id])
            ->assertJsonMissing(['slug' => 'zorro-secreto-oculto']);
    }

    // ─────────────── Fallback: límite, filtros, contrato ───────────────

    public function test_search_instant_returns_exactly_eight_when_more_match(): void
    {
        $this->breakSearchEngine();
        for ($i = 0; $i < 11; $i++) {
            $this->publishedBook("Zorro {$i}");
        }

        $data = $this->getJson('/api/books/search-instant?q=Zorro')->assertOk()->json('data');
        $this->assertCount(8, $data, 'search-instant debe devolver exactamente 8.');
    }

    public function test_fallback_preserves_category_author_and_language_filters(): void
    {
        $this->breakSearchEngine();

        $catAuthor = Author::factory()->create(['slug' => 'ana-autora']);
        $wanted = $this->publishedBook('Zorro Deseado', ['author_id' => $catAuthor->id, 'language' => 'es']);
        $category = \App\Models\Category::factory()->create(['slug' => 'aventura']);
        $wanted->categories()->attach($category->id);

        $otherAuthor = Author::factory()->create(['slug' => 'otro-autor']);
        $decoy = $this->publishedBook('Zorro Descartado', ['author_id' => $otherAuthor->id, 'language' => 'en']);

        // category
        $ids = $this->ids($this->getJson('/api/books?search=Zorro&category=aventura')->assertOk()->json('data'));
        $this->assertSame([$wanted->id], $ids, 'Filtro de categoría en fallback.');

        // author
        $ids = $this->ids($this->getJson('/api/books?search=Zorro&author=ana-autora')->assertOk()->json('data'));
        $this->assertSame([$wanted->id], $ids, 'Filtro de autor en fallback.');

        // language
        $ids = $this->ids($this->getJson('/api/books?search=Zorro&language=es')->assertOk()->json('data'));
        $this->assertContains($wanted->id, $ids);
        $this->assertNotContains($decoy->id, $ids, 'Filtro de idioma en fallback.');
    }

    public function test_fallback_is_anonymous_and_preserves_json_contract(): void
    {
        $this->breakSearchEngine();
        $this->publishedBook('Zorro Rojo');

        $this->getJson('/api/books?search=Zorro')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'title', 'slug', 'access_type']],
                'links',
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ]);

        $this->getJson('/api/books/search-instant?q=Zorro')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'title', 'slug']]]);
    }

    public function test_empty_term_documents_current_behavior(): void
    {
        $book = $this->publishedBook('Cualquier Titulo');

        // index sin término → catálogo público paginado (no error).
        $ids = $this->ids($this->getJson('/api/books')->assertOk()->json('data'));
        $this->assertContains($book->id, $ids);

        // search-instant con q vacío → contrato { data: [] } exacto.
        $this->getJson('/api/books/search-instant?q=')->assertOk()->assertExactJson(['data' => []]);
    }

    // ─────────────── Unicode / caracteres especiales (seguridad del fallback) ───────────────

    public function test_fallback_matches_unicode_exactly(): void
    {
        $this->breakSearchEngine();
        $unicode = $this->publishedBook('Amélie Poulain');
        $decoy = $this->publishedBook('Zulú Distinto');

        $ids = $this->ids($this->getJson('/api/books?search='.rawurlencode('Amélie'))->assertOk()->json('data'));
        $this->assertContains($unicode->id, $ids);
        $this->assertNotContains($decoy->id, $ids);
    }

    public function test_special_characters_match_literally_not_as_wildcards(): void
    {
        $this->breakSearchEngine();

        // '%' literal: casa "50%" pero NO "50ABC".
        $percent = $this->publishedBook('Descuento 50% Total');
        $percentDecoy = $this->publishedBook('Descuento 50ABC Total');
        $ids = $this->ids($this->getJson('/api/books?search='.rawurlencode('50%'))->assertOk()->json('data'));
        $this->assertContains($percent->id, $ids);
        $this->assertNotContains($percentDecoy->id, $ids, "'%' debe tratarse literalmente.");

        // '_' literal: casa "a_b" pero NO "axb".
        $under = $this->publishedBook('token a_b fin');
        $underDecoy = $this->publishedBook('token axb fin');
        $ids = $this->ids($this->getJson('/api/books?search='.rawurlencode('a_b'))->assertOk()->json('data'));
        $this->assertContains($under->id, $ids);
        $this->assertNotContains($underDecoy->id, $ids, "'_' debe tratarse literalmente.");

        // '\' literal: casa "back\slash" pero NO "backXslash".
        $back = $this->publishedBook('ruta back\\slash aqui');
        $backDecoy = $this->publishedBook('ruta backXslash aqui');
        $ids = $this->ids($this->getJson('/api/books?search='.rawurlencode('back\\slash'))->assertOk()->json('data'));
        $this->assertContains($back->id, $ids);
        $this->assertNotContains($backDecoy->id, $ids, "'\\' debe tratarse literalmente.");
    }

    // ─────────────── per_page seguro ───────────────

    /**
     * @dataProvider perPageProvider
     */
    public function test_per_page_is_normalized(string $query, int $expectedPerPage, int $expectedCount): void
    {
        $this->breakSearchEngine();
        for ($i = 0; $i < 15; $i++) {
            $this->publishedBook("Zorro {$i}");
        }

        $response = $this->getJson('/api/books?search=Zorro'.$query)->assertOk();

        $this->assertSame($expectedPerPage, $response->json('meta.per_page'));
        $this->assertCount($expectedCount, $response->json('data'));
    }

    public static function perPageProvider(): array
    {
        return [
            'ausente'         => ['', 12, 12],
            'per_page=1'      => ['&per_page=1', 1, 1],
            'per_page=60'     => ['&per_page=60', 60, 15],
            'per_page=999'    => ['&per_page=999', 60, 15],
            'per_page=0'      => ['&per_page=0', 12, 12],
            'per_page=-5'     => ['&per_page=-5', 12, 12],
            'per_page=abc'    => ['&per_page=abc', 12, 12],
            'per_page=12.0'   => ['&per_page=12.0', 12, 12],
            'array'           => ['&per_page[]=5', 12, 12],
            'array anidado'   => ['&per_page[x]=5', 12, 12],
            'repetido'        => ['&per_page=5&per_page=10', 10, 10],
            '01 con cero'     => ['&per_page=01', 1, 1],
            '%2B5 (+5)'       => ['&per_page=%2B5', 12, 12],
            'con espacios'    => ['&per_page=%205%20', 5, 5],
        ];
    }

    public function test_no_uncontrolled_500_when_engine_down(): void
    {
        $this->breakSearchEngine();

        $this->getJson('/api/books?search=cualquier-cosa')->assertOk();
        $this->getJson('/api/books/search-instant?q=cualquier-cosa')->assertOk();
    }
}
