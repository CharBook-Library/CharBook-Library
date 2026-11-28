<?php

namespace Tests\Feature;

use App\Models\Anthology;
use App\Models\Author;
use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Rutas DIRECTAS de antologías (no solo vía perfil):
 *  - GET /api/users/{username}/anthologies (forUser)
 *  - GET /api/anthologies/{slug} (show)
 * Una antología pública no debe exponer ni contar obras ocultas/borrador/soft-
 * deleted; conserva privacidad is_public, 403/404 y notas/posiciones públicas.
 */
class AnthologyVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title, string $slug, array $attrs = []): Book
    {
        return Book::factory()->create(array_merge([
            'title' => $title,
            'slug' => $slug,
            'is_published' => true,
            'is_hidden' => false,
            'cover_url' => "https://covers.test/{$slug}.jpg",
            'author_id' => Author::factory(),
        ], $attrs));
    }

    private function ids(?array $data): array
    {
        return array_map(fn ($row) => $row['book']['id'], $data ?? []);
    }

    /** Antología pública de $owner con una matriz de visibilidad. */
    private function anthologyWithMatrix(User $owner): array
    {
        $anthology = Anthology::create([
            'user_id' => $owner->id,
            'title' => 'Colección',
            'slug' => 'coleccion-'.$owner->id,
            'is_public' => true,
        ]);
        $visible = $this->book('Visible', 'ant-visible', ['author_id' => Author::factory()]);
        $hidden = $this->book('Oculto', 'ant-hidden-xyz', ['is_hidden' => true, 'cover_url' => 'https://covers.test/ant-hidden-cover-xyz.jpg']);
        $draft = $this->book('Borrador', 'ant-draft-xyz', ['is_published' => false]);
        $deleted = $this->book('Borrado', 'ant-deleted-xyz');
        $anthology->books()->attach($visible->id, ['position' => 1, 'note' => 'nota visible']);
        $anthology->books()->attach($hidden->id, ['position' => 2, 'note' => 'nota oculta xyz']);
        $anthology->books()->attach($draft->id, ['position' => 3]);
        $anthology->books()->attach($deleted->id, ['position' => 4]);
        $deleted->delete();

        return compact('anthology', 'visible', 'hidden', 'draft', 'deleted');
    }

    // ─────────────── forUser ───────────────

    public function test_for_user_public_anthology_counts_and_covers_only_visible(): void
    {
        $owner = User::factory()->create(['username' => 'coleccionista', 'is_public_profile' => true]);
        $m = $this->anthologyWithMatrix($owner);

        $resp = $this->getJson('/api/users/coleccionista/anthologies')->assertOk();
        $row = collect($resp->json('data'))->firstWhere('id', $m['anthology']->id);

        $this->assertNotNull($row);
        $this->assertSame(1, $row['books_count']);
        $this->assertSame(["https://covers.test/ant-visible.jpg"], $row['cover_books']);
        $resp->assertDontSee('ant-hidden-cover-xyz');
        $resp->assertDontSee('ant-hidden-xyz');
    }

    // ─────────────── show ───────────────

    public function test_show_public_anthology_excludes_hidden_and_keeps_public_pivot(): void
    {
        $owner = User::factory()->create();
        $m = $this->anthologyWithMatrix($owner);

        $resp = $this->getJson("/api/anthologies/{$m['anthology']->slug}")->assertOk();

        $this->assertSame(1, $resp->json('data.books_count'));
        $this->assertSame([$m['visible']->id], $this->ids($resp->json('data.books')));
        // Nota y posición del libro público se conservan.
        $this->assertSame('nota visible', $resp->json('data.books.0.note'));
        $this->assertSame(1, $resp->json('data.books.0.position'));
        // Ningún metadato del oculto (título, slug, cover, nota).
        $resp->assertDontSee('ant-hidden-xyz');
        $resp->assertDontSee('ant-hidden-cover-xyz');
        $resp->assertDontSee('nota oculta xyz');
    }

    public function test_show_anonymous_never_sees_hidden(): void
    {
        $owner = User::factory()->create();
        $m = $this->anthologyWithMatrix($owner);

        $this->getJson("/api/anthologies/{$m['anthology']->slug}")
            ->assertOk()
            ->assertDontSee('ant-hidden-xyz');
    }

    public function test_show_authenticated_visitor_never_sees_hidden(): void
    {
        $owner = User::factory()->create();
        $m = $this->anthologyWithMatrix($owner);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/anthologies/{$m['anthology']->slug}")
            ->assertOk()
            ->assertJsonPath('data.books_count', 1)
            ->assertDontSee('ant-hidden-xyz');
    }

    public function test_private_anthology_privacy_is_preserved(): void
    {
        $owner = User::factory()->create();
        $private = Anthology::create([
            'user_id' => $owner->id, 'title' => 'Privada', 'slug' => 'privada', 'is_public' => false,
        ]);

        // Anónimo y visitante autenticado → 403.
        $this->getJson('/api/anthologies/privada')->assertForbidden();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/anthologies/privada')->assertForbidden();
    }

    public function test_owner_keeps_full_management_view(): void
    {
        $owner = User::factory()->create();
        $m = $this->anthologyWithMatrix($owner);

        // El propietario ve su vista completa (incluye el oculto): semántica
        // de gestión preservada (los borradores/soft-deleted siguen sujetos a
        // is_published/SoftDeletes de la relación).
        Sanctum::actingAs($owner);
        $ids = $this->ids($this->getJson("/api/anthologies/{$m['anthology']->slug}")->assertOk()->json('data.books'));

        $this->assertContains($m['visible']->id, $ids);
        $this->assertContains($m['hidden']->id, $ids, 'El dueño conserva su vista completa.');
    }

    // ─────────────── límite y orden de portadas ───────────────

    public function test_cover_preview_limit_excludes_hidden_before_limiting(): void
    {
        $owner = User::factory()->create(['username' => 'portadas', 'is_public_profile' => true]);
        $anthology = Anthology::create([
            'user_id' => $owner->id, 'title' => 'Portadas', 'slug' => 'portadas-ant', 'is_public' => true,
        ]);

        // Intercalado: visible/oculto/... con 5 visibles y 3 ocultos. Sin el filtro
        // previo al límite, los ocultos ocuparían slots de portada.
        $pos = 1;
        for ($i = 0; $i < 5; $i++) {
            $v = $this->book("Vis {$i}", "pv-vis-{$i}");
            $anthology->books()->attach($v->id, ['position' => $pos++]);
            if ($i < 3) {
                $h = $this->book("Ocu {$i}", "pv-hidden-{$i}-xyz", ['is_hidden' => true]);
                $anthology->books()->attach($h->id, ['position' => $pos++]);
            }
        }

        $resp = $this->getJson('/api/users/portadas/anthologies')->assertOk();
        $row = collect($resp->json('data'))->firstWhere('id', $anthology->id);

        $this->assertSame(5, $row['books_count'], 'Cuenta solo las 5 visibles.');
        $this->assertCount(4, $row['cover_books'], 'La portada mantiene el límite de 4.');
        $resp->assertDontSee('pv-hidden-0-xyz');
        $resp->assertDontSee('pv-hidden-1-xyz');
        $resp->assertDontSee('pv-hidden-2-xyz');
    }
}
