<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Tests\TestCase;

/**
 * PostgreSQL y Meilisearch deben contar la misma historia: si un libro deja de
 * ser públicamente legible, su documento tiene que salir del índice, y si vuelve
 * a serlo, tiene que reentrar.
 *
 * Se espía el motor de búsqueda para observar lo que REALMENTE se le envía, en
 * vez de deducirlo del estado de la base.
 *
 * Contexto de configuración (verificado, no supuesto): `scout.queue=false` y
 * `scout.after_commit=false`, así que la indexación es síncrona; y
 * `scout.soft_delete=false`, así que un borrado lógico se trata como retirada
 * del índice —que es justo lo que exige la política pública—.
 */
class BookIndexConsistencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $indexados = [];

    /** @var list<string> */
    private array $retirados = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexados = [];
        $this->retirados = [];

        $motor = \Mockery::mock(Engine::class);
        $motor->shouldReceive('update')->andReturnUsing(function ($modelos): void {
            foreach ($modelos as $m) {
                $this->indexados[] = $m->slug;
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

    private function libro(array $extra = []): Book
    {
        $autor = Author::firstOrCreate(['name' => 'Autor QA'], ['slug' => 'autor-qa']);

        return Book::create(array_merge([
            'title' => 'Obra QA',
            'slug' => 'obra-qa',
            'description' => 'x',
            'author_id' => $autor->id,
            'file_type' => 'epub',
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'is_hidden' => false,
        ], $extra));
    }

    private function reiniciarEspia(): void
    {
        $this->indexados = [];
        $this->retirados = [];
    }

    public function test_publishing_puts_the_book_in_the_index(): void
    {
        $this->libro();

        $this->assertContains('obra-qa', $this->indexados);
        $this->assertSame([], $this->retirados);
    }

    public function test_an_unpublished_book_never_enters_the_index(): void
    {
        $this->libro(['is_published' => false]);

        $this->assertNotContains('obra-qa', $this->indexados);
    }

    public function test_hiding_removes_it_from_the_index(): void
    {
        $libro = $this->libro();
        $this->reiniciarEspia();

        $libro->forceFill(['is_hidden' => true])->save();

        $this->assertContains('obra-qa', $this->retirados, 'Ocultar debe retirar del índice.');
        $this->assertNotContains('obra-qa', $this->indexados);
    }

    public function test_unpublishing_removes_it_from_the_index(): void
    {
        $libro = $this->libro();
        $this->reiniciarEspia();

        $libro->forceFill(['is_published' => false])->save();

        $this->assertContains('obra-qa', $this->retirados);
    }

    public function test_a_soft_delete_removes_it_from_the_index(): void
    {
        $libro = $this->libro();
        $this->reiniciarEspia();

        $libro->delete();

        $this->assertContains('obra-qa', $this->retirados,
            'Un libro eliminado lógicamente no puede seguir siendo buscable.');
    }

    /**
     * El camino que más fácil se olvida: restaurar. Si `restore()` no reindexa,
     * el libro vuelve al catálogo SQL pero queda invisible en la búsqueda.
     */
    public function test_restoring_puts_it_back_in_the_index(): void
    {
        $libro = $this->libro();
        $libro->delete();
        $this->reiniciarEspia();

        $libro->restore();

        $this->assertContains('obra-qa', $this->indexados,
            'Restaurar debe devolver el libro al índice.');
    }

    /** Restaurar un libro que sigue oculto NO puede reindexarlo. */
    public function test_restoring_a_hidden_book_does_not_index_it(): void
    {
        $libro = $this->libro(['is_hidden' => true]);
        $libro->delete();
        $this->reiniciarEspia();

        $libro->restore();

        $this->assertNotContains('obra-qa', $this->indexados);
    }

    public function test_republishing_puts_it_back_in_the_index(): void
    {
        $libro = $this->libro(['is_published' => false]);
        $this->reiniciarEspia();

        $libro->forceFill(['is_published' => true])->save();

        $this->assertContains('obra-qa', $this->indexados);
    }
}
