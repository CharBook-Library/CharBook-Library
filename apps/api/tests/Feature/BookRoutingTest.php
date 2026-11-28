<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\BookController;
use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Routing público de /api/books.
 *
 * `GET /api/books/search-instant` debe resolver SIEMPRE a
 * BookController::searchInstant y nunca ser capturado por el comodín
 * `GET /api/books/{book:slug}` (que intentaría cargar un libro con slug
 * "search-instant" → 404). Las rutas estáticas deben registrarse antes que la
 * dinámica hermana.
 *
 * Hermético: SCOUT_DRIVER=collection (sin Meilisearch real).
 */
class BookRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Sin llamadas externas de búsqueda: motor en colección (sobre SQLite).
        Config::set('scout.driver', 'collection');
    }

    /** 1) La ruta estática se registra ANTES del comodín en la colección. */
    public function test_search_instant_is_registered_before_the_dynamic_book_route(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->values();

        $staticPos = $uris->search('api/books/search-instant');
        $dynamicPos = $uris->search('api/books/{book}');

        $this->assertNotFalse($staticPos, 'No existe la ruta api/books/search-instant.');
        $this->assertNotFalse($dynamicPos, 'No existe la ruta comodín api/books/{book}.');
        $this->assertLessThan(
            $dynamicPos,
            $staticPos,
            'search-instant debe registrarse antes que el comodín {book:slug}.'
        );
    }

    /**
     * 2 + 3) Con una consulta válida resuelve a searchInstant (contrato {data:[]})
     * y NO intenta cargar un Book con slug "search-instant" (no existe → sería 404).
     */
    public function test_search_instant_resolves_to_the_search_action_not_a_book_lookup(): void
    {
        $this->assertDatabaseMissing('books', ['slug' => 'search-instant']);

        $this->getJson('/api/books/search-instant?q=algo')
            ->assertOk()
            ->assertJsonStructure(['data']);

        // La URI resuelve la acción de búsqueda, no el comodín show().
        $this->assertSame(
            BookController::class.'@searchInstant',
            Route::getRoutes()
                ->match(Request::create('/api/books/search-instant', 'GET'))
                ->getActionName(),
            'La URI debe resolver a searchInstant.'
        );
    }

    /** Con q vacío también responde el contrato de searchInstant (no 404). */
    public function test_search_instant_with_empty_query_returns_the_search_contract(): void
    {
        $this->getJson('/api/books/search-instant?q=')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    /** 4) Un libro normal por slug sigue resolviendo a show(). */
    public function test_normal_book_slug_still_resolves_to_show(): void
    {
        $book = Book::factory()->create([
            'author_id' => Author::factory(),
            'slug' => 'un-libro-normal',
        ]);

        $this->getJson('/api/books/un-libro-normal')
            ->assertOk()
            ->assertJsonPath('data.slug', 'un-libro-normal')
            ->assertJsonPath('data.id', $book->id);
    }

    /** 5) Un slug PARECIDO ("search-instant-book") sigue funcionando por show(). */
    public function test_slug_similar_to_search_instant_still_resolves_to_show(): void
    {
        $book = Book::factory()->create([
            'author_id' => Author::factory(),
            'slug' => 'search-instant-book',
        ]);

        $this->getJson('/api/books/search-instant-book')
            ->assertOk()
            ->assertJsonPath('data.slug', 'search-instant-book')
            ->assertJsonPath('data.id', $book->id);
    }

    /**
     * 6) featured / recent / popular tampoco quedan ensombrecidas: cada una
     * resuelve a su propia acción (están antes del comodín).
     */
    public function test_static_book_list_routes_are_not_shadowed(): void
    {
        $controller = BookController::class;
        $expected = [
            'api/books/featured' => $controller.'@featured',
            'api/books/recent' => $controller.'@recent',
            'api/books/popular' => $controller.'@popular',
        ];

        foreach ($expected as $uri => $action) {
            $resolved = Route::getRoutes()
                ->match(Request::create('/'.$uri, 'GET'))
                ->getActionName();

            $this->assertSame($action, $resolved, "La ruta {$uri} no debe estar ensombrecida.");
        }

        // Y responden 200 (no intentan resolver un libro por slug).
        $this->getJson('/api/books/featured')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/api/books/recent')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/api/books/popular')->assertOk()->assertJsonStructure(['data']);
    }
}
