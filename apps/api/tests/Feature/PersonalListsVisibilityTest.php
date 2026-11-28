<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `/api/me/favorites` y `/api/me/shelf` filtraban solo por `is_published`, así que
 * un libro ocultado por moderación (`is_hidden=true`) o eliminado lógicamente
 * seguía sirviendo sus metadatos a quien lo tuviera guardado.
 *
 * Ambos son listados de catálogo y deben aplicar la MISMA política pública que
 * `scopePubliclyVisible()` y `shouldBeSearchable()`.
 */
class PersonalListsVisibilityTest extends TestCase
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

    /** @return array{0:User,1:array<string,Book>} */
    private function usuarioConLosCuatroEstados(): array
    {
        $usuario = User::factory()->create();

        $libros = [
            'visible' => $this->libro('visible'),
            'oculto' => $this->libro('oculto', ['is_hidden' => true]),
            'despublicado' => $this->libro('despublicado', ['is_published' => false]),
            'borrado' => $this->libro('borrado'),
        ];
        $libros['borrado']->delete();

        return [$usuario, $libros];
    }

    private function slugsDe(array $json): array
    {
        return array_map(fn (array $b) => $b['slug'], $json['data']);
    }

    public function test_favorites_only_returns_publicly_visible_books(): void
    {
        [$usuario, $libros] = $this->usuarioConLosCuatroEstados();

        foreach ($libros as $libro) {
            $usuario->favoriteBooks()->attach($libro->id);
        }

        $respuesta = $this->actingAs($usuario)->getJson('/api/me/favorites');
        $respuesta->assertOk();

        $slugs = $this->slugsDe($respuesta->json());
        $this->assertSame(['visible'], $slugs,
            'Solo el libro público debe listarse en favoritos.');
    }

    public function test_shelf_only_returns_publicly_visible_books(): void
    {
        [$usuario, $libros] = $this->usuarioConLosCuatroEstados();

        foreach ($libros as $libro) {
            $usuario->shelf()->attach($libro->id, ['status' => 'reading']);
        }

        $respuesta = $this->actingAs($usuario)->getJson('/api/me/shelf');
        $respuesta->assertOk();

        $this->assertSame(['visible'], $this->slugsDe($respuesta->json()),
            'Solo el libro público debe listarse en la estantería.');
    }

    /**
     * El caso concreto que motivó la corrección: moderar un libro debe retirarlo
     * de las listas personales de quien ya lo tenía guardado.
     */
    public function test_hiding_a_book_removes_it_from_lists_the_user_already_had(): void
    {
        $usuario = User::factory()->create();
        $libro = $this->libro('sera-ocultado');

        $usuario->favoriteBooks()->attach($libro->id);
        $usuario->shelf()->attach($libro->id, ['status' => 'reading']);

        // Antes de moderar: se ve en ambas listas.
        $this->assertSame(['sera-ocultado'],
            $this->slugsDe($this->actingAs($usuario)->getJson('/api/me/favorites')->json()));
        $this->assertSame(['sera-ocultado'],
            $this->slugsDe($this->actingAs($usuario)->getJson('/api/me/shelf')->json()));

        $libro->forceFill(['is_hidden' => true])->save();

        // Después: desaparece de ambas, aunque el favorito y el estante persistan.
        $this->assertSame([],
            $this->slugsDe($this->actingAs($usuario)->getJson('/api/me/favorites')->json()));
        $this->assertSame([],
            $this->slugsDe($this->actingAs($usuario)->getJson('/api/me/shelf')->json()));

        $this->assertSame(1, $usuario->favoriteBooks()->withoutGlobalScopes()->count(),
            'El favorito NO se borra: solo deja de mostrarse.');
    }

    public function test_the_shelf_status_filter_also_respects_visibility(): void
    {
        $usuario = User::factory()->create();
        $visible = $this->libro('visible');
        $oculto = $this->libro('oculto', ['is_hidden' => true]);

        $usuario->shelf()->attach($visible->id, ['status' => 'reading']);
        $usuario->shelf()->attach($oculto->id, ['status' => 'reading']);

        $respuesta = $this->actingAs($usuario)->getJson('/api/me/shelf?status=reading');
        $respuesta->assertOk();

        $this->assertSame(['visible'], $this->slugsDe($respuesta->json()),
            'El filtro por estado no puede saltarse la visibilidad.');
    }
}
