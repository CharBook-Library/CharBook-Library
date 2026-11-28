<?php

namespace Tests\Feature;

use App\Models\Anthology;
use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Visibilidad pública transversal: ningún endpoint de descubrimiento (autores,
 * categorías, creadores, perfiles) debe mostrar ni CONTAR obras is_hidden=true,
 * borradores o soft-deleted. Slugs de obras no públicas son únicos y se comprueba
 * con assertDontSee que no aparecen en ningún punto del JSON.
 */
class PublicDiscoveryVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
    }

    private function book(string $title, string $slug, array $attrs = []): Book
    {
        return Book::factory()->create(array_merge([
            'title' => $title,
            'slug' => $slug,
            'is_published' => true,
            'is_hidden' => false,
            'author_id' => Author::factory(),
        ], $attrs));
    }

    private function ids(?array $data): array
    {
        return array_map(fn ($row) => $row['id'], $data ?? []);
    }

    // ─────────────── AuthorController ───────────────

    public function test_author_index_and_show_only_count_and_list_visible_books(): void
    {
        $author = Author::factory()->create(['slug' => 'ana-autora']);
        $visible = $this->book('Visible', 'ath-visible', ['author_id' => $author->id]);
        $this->book('Oculto', 'ath-hidden-xyz', ['author_id' => $author->id, 'is_hidden' => true]);
        $this->book('Borrador', 'ath-draft', ['author_id' => $author->id, 'is_published' => false]);
        $deleted = $this->book('Borrado', 'ath-deleted', ['author_id' => $author->id]);
        $deleted->delete();

        // index → books_count solo visibles.
        $index = $this->getJson('/api/authors')->assertOk();
        $row = collect($index->json('data'))->firstWhere('id', $author->id);
        $this->assertSame(1, $row['books_count']);

        // show → books_count + lista solo visibles; sin metadatos del oculto.
        $show = $this->getJson('/api/authors/ana-autora')->assertOk();
        $this->assertSame(1, $show->json('data.books_count'));
        $this->assertSame([$visible->id], $this->ids($show->json('books')));
        $show->assertDontSee('ath-hidden-xyz');
    }

    // ─────────────── CategoryController ───────────────

    public function test_category_counts_only_visible_books(): void
    {
        $category = Category::factory()->create(['slug' => 'aventura']);
        $visible = $this->book('Visible', 'cat-visible');
        $hidden = $this->book('Oculto', 'cat-hidden-xyz', ['is_hidden' => true]);
        $draft = $this->book('Borrador', 'cat-draft', ['is_published' => false]);
        $deleted = $this->book('Borrado', 'cat-deleted');
        $deleted->delete();
        foreach ([$visible, $hidden, $draft, $deleted] as $b) {
            $b->categories()->attach($category->id);
        }

        $index = $this->getJson('/api/categories')->assertOk();
        $row = collect($index->json('data'))->firstWhere('id', $category->id);
        $this->assertSame(1, $row['books_count']);

        $show = $this->getJson('/api/categories/aventura')->assertOk();
        $this->assertSame(1, $show->json('data.books_count'));
    }

    // ─────────────── CreatorsDirectoryController ───────────────

    private function creator(array $attrs = []): User
    {
        $u = User::factory()->create(array_merge([
            'creator_status' => 'approved',
            'is_public_profile' => true,
        ], $attrs));
        $u->assignRole('creator');

        return $u;
    }

    public function test_creators_books_excludes_non_public(): void
    {
        $c = $this->creator();
        $visible = $this->book('Visible', 'cb-visible', ['creator_id' => $c->id]);
        $this->book('Oculto', 'cb-hidden-xyz', ['creator_id' => $c->id, 'is_hidden' => true]);
        $this->book('Borrador', 'cb-draft', ['creator_id' => $c->id, 'is_published' => false]);
        $deleted = $this->book('Borrado', 'cb-deleted', ['creator_id' => $c->id]);
        $deleted->delete();

        $resp = $this->getJson('/api/creators/books')->assertOk();
        $this->assertSame([$visible->id], $this->ids($resp->json('data')));
        $resp->assertDontSee('cb-hidden-xyz');
    }

    public function test_creators_directory_book_count_only_visible(): void
    {
        $c = $this->creator();
        $this->book('V', 'dir-visible', ['creator_id' => $c->id]);
        $this->book('H', 'dir-hidden-xyz', ['creator_id' => $c->id, 'is_hidden' => true]);
        $this->book('D', 'dir-draft', ['creator_id' => $c->id, 'is_published' => false]);

        Sanctum::actingAs(User::factory()->create());
        $resp = $this->getJson('/api/creators')->assertOk();

        $all = collect($resp->json('featured'))
            ->merge($resp->json('verified'))
            ->merge($resp->json('basic'));
        $row = $all->firstWhere('id', $c->id);

        $this->assertNotNull($row);
        $this->assertSame(1, $row['stats']['books'], 'stats.books debe contar solo obras visibles.');
        $resp->assertDontSee('dir-hidden-xyz');
    }

    public function test_creator_with_only_hidden_book_not_listed_in_basic(): void
    {
        // Usuario NO aprobado (candidato a "basic") cuya única obra está oculta.
        $plain = User::factory()->create(['is_public_profile' => true, 'creator_status' => 'none']);
        $this->book('Solo Oculto', 'basic-only-hidden', ['creator_id' => $plain->id, 'is_hidden' => true]);

        Sanctum::actingAs(User::factory()->create());
        $basic = collect($this->getJson('/api/creators')->assertOk()->json('basic'));

        $this->assertNull($basic->firstWhere('id', $plain->id), 'Un creador con solo obra oculta no debe entrar en basic.');
    }

    public function test_creators_categories_count_only_visible(): void
    {
        $c = $this->creator();
        $category = Category::factory()->create(['slug' => 'fantasia']);
        $visible = $this->book('V', 'cc-visible', ['creator_id' => $c->id]);
        $hidden = $this->book('H', 'cc-hidden-xyz', ['creator_id' => $c->id, 'is_hidden' => true]);
        $visible->categories()->attach($category->id);
        $hidden->categories()->attach($category->id);

        $resp = $this->getJson('/api/creators/categories')->assertOk();
        $row = collect($resp->json('data'))->firstWhere('id', $category->id);

        $this->assertNotNull($row);
        $this->assertSame(1, $row['books_count']);
    }

    // ─────────────── ProfileController (perfil público) ───────────────

    public function test_creator_profile_catalog_and_count_only_visible(): void
    {
        $c = $this->creator(['username' => 'crea']);
        $visible = $this->book('Visible', 'pf-visible', ['creator_id' => $c->id]);
        $this->book('Oculto', 'pf-hidden-xyz', ['creator_id' => $c->id, 'is_hidden' => true]);
        $this->book('Borrador', 'pf-draft', ['creator_id' => $c->id, 'is_published' => false]);
        $deleted = $this->book('Borrado', 'pf-deleted', ['creator_id' => $c->id]);
        $deleted->delete();

        $resp = $this->getJson('/api/users/crea')->assertOk();

        $this->assertSame([$visible->id], $this->ids($resp->json('data.creator_books')));
        $this->assertSame(1, $resp->json('data.stats.books_as_creator'));
        $resp->assertDontSee('pf-hidden-xyz');
    }

    public function test_public_profile_showcase_excludes_hidden_books(): void
    {
        $reader = User::factory()->create(['username' => 'lector', 'is_public_profile' => true]);
        $visible = $this->book('Fav Visible', 'sh-visible');
        $hidden = $this->book('Fav Oculto', 'sh-hidden-xyz', ['is_hidden' => true]);

        $reader->favoriteBooks()->attach([$visible->id, $hidden->id]);
        $reader->shelf()->attach($visible->id, ['status' => 'reading', 'started_at' => now()]);
        $reader->shelf()->attach($hidden->id, ['status' => 'reading', 'started_at' => now()]);
        $extraRead = $this->book('Leido', 'sh-read', ['author_id' => $visible->author_id]);
        $hiddenRead = $this->book('Leido Oculto', 'sh-read-hidden-xyz', ['is_hidden' => true]);
        $reader->shelf()->attach($extraRead->id, ['status' => 'read', 'finished_at' => now()]);
        $reader->shelf()->attach($hiddenRead->id, ['status' => 'read', 'finished_at' => now()]);

        $resp = $this->getJson('/api/users/lector')->assertOk();

        $this->assertSame([$visible->id], $this->ids($resp->json('data.favorite_books')));
        $this->assertSame([$visible->id], $this->ids($resp->json('data.currently_reading')));
        $this->assertSame([$extraRead->id], $this->ids($resp->json('data.read_books')));
        $resp->assertDontSee('sh-hidden-xyz');
        $resp->assertDontSee('sh-read-hidden-xyz');
    }

    public function test_public_profile_reviews_do_not_expose_hidden_books(): void
    {
        $reader = User::factory()->create(['username' => 'critico', 'is_public_profile' => true]);
        $visible = $this->book('Reseñado Visible', 'rv-visible');
        $hidden = $this->book('Reseñado Oculto', 'rv-hidden-xyz', ['is_hidden' => true]);
        Review::factory()->create(['user_id' => $reader->id, 'book_id' => $visible->id]);
        Review::factory()->create(['user_id' => $reader->id, 'book_id' => $hidden->id]);

        $resp = $this->getJson('/api/users/critico')->assertOk();

        $reviewedBookIds = array_filter(array_map(
            fn ($r) => $r['book']['id'] ?? null,
            $resp->json('data.recent_reviews') ?? []
        ));
        $this->assertSame([$visible->id], array_values($reviewedBookIds));
        $resp->assertDontSee('rv-hidden-xyz');
    }

    public function test_public_profile_anthologies_do_not_nest_hidden_books(): void
    {
        $reader = User::factory()->create(['username' => 'coleccionista', 'is_public_profile' => true]);
        $anthology = Anthology::create([
            'user_id' => $reader->id,
            'title' => 'Mi Colección',
            'is_public' => true,
        ]);
        $visible = $this->book('Ant Visible', 'an-visible');
        $hidden = $this->book('Ant Oculto', 'an-hidden-xyz', ['is_hidden' => true]);
        $anthology->books()->attach($visible->id, ['position' => 1]);
        $anthology->books()->attach($hidden->id, ['position' => 2]);

        $resp = $this->getJson('/api/users/coleccionista')->assertOk();

        $anthologyRow = collect($resp->json('data.anthologies'))->firstWhere('id', $anthology->id);
        $this->assertNotNull($anthologyRow);
        $this->assertSame(1, $anthologyRow['books_count'], 'El conteo de la antología solo cuenta libros visibles.');
        $resp->assertDontSee('an-hidden-xyz');
    }

    public function test_anonymous_viewer_never_sees_hidden_metadata(): void
    {
        $c = $this->creator(['username' => 'anon-crea']);
        $this->book('Visible', 'anon-visible', ['creator_id' => $c->id]);
        $this->book('Oculto', 'anon-hidden-xyz', ['creator_id' => $c->id, 'is_hidden' => true]);

        // Sin autenticación.
        $this->getJson('/api/users/anon-crea')->assertOk()->assertDontSee('anon-hidden-xyz');
        $this->getJson('/api/creators/books')->assertOk()->assertDontSee('anon-hidden-xyz');
    }

    // ─────────────── Privacidad conservada ───────────────

    public function test_private_profile_privacy_is_preserved(): void
    {
        $owner = User::factory()->create(['username' => 'privado', 'is_public_profile' => false]);
        $visible = $this->book('Privado Fav', 'priv-fav');
        $owner->favoriteBooks()->attach($visible->id);

        // Visitante autenticado distinto del dueño: perfil privado → sin vitrina.
        Sanctum::actingAs(User::factory()->create());
        $resp = $this->getJson('/api/users/privado')->assertOk();

        $this->assertTrue($resp->json('meta.is_private'));
        // La corrección no expone información previamente privada.
        $this->assertEmpty($resp->json('data.favorite_books') ?? []);
        $resp->assertDontSee('priv-fav');
    }
}
