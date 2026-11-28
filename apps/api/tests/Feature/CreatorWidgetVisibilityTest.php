<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\CreatorWidget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Los widgets del creador (perfil público) no deben exponer el libro anidado si
 * ya no es públicamente visible: se serializa book=null (sin id/título/slug/cover).
 * Se conserva la regla propia del widget (is_published).
 */
class CreatorWidgetVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
    }

    private function creator(): User
    {
        $u = User::factory()->create([
            'username' => 'crea-widgets',
            'creator_status' => 'approved',
            'is_public_profile' => true,
        ]);
        $u->assignRole('creator');

        return $u;
    }

    private function book(string $slug, array $attrs = []): Book
    {
        return Book::factory()->create(array_merge([
            'title' => 'B '.$slug,
            'slug' => $slug,
            'is_published' => true,
            'is_hidden' => false,
            'cover_url' => "https://covers.test/{$slug}.jpg",
            'author_id' => Author::factory(),
        ], $attrs));
    }

    private function widget(User $c, string $type, ?Book $book, bool $published = true): CreatorWidget
    {
        return CreatorWidget::create([
            'user_id' => $c->id,
            'type' => $type,
            'title' => "Widget {$type}",
            'book_id' => $book?->id,
            'is_published' => $published,
            'position' => 1,
        ]);
    }

    public function test_widget_with_visible_book_exposes_it(): void
    {
        $c = $this->creator();
        $visible = $this->book('wg-visible');
        $this->widget($c, 'new_arrival', $visible);

        $this->getJson('/api/users/crea-widgets')
            ->assertOk()
            ->assertJsonPath('data.creator_widgets.new_arrival.0.book.id', $visible->id);
    }

    public function test_widget_with_non_public_book_returns_null_book(): void
    {
        $c = $this->creator();
        $hidden = $this->book('wg-hidden-xyz', ['is_hidden' => true]);
        $draft = $this->book('wg-draft-xyz', ['is_published' => false]);
        $deleted = $this->book('wg-deleted-xyz');
        $this->widget($c, 'link', $hidden);
        $this->widget($c, 'event', $draft);
        $this->widget($c, 'tip', $deleted);
        $deleted->delete();

        $resp = $this->getJson('/api/users/crea-widgets')->assertOk();

        $this->assertNull($resp->json('data.creator_widgets.link.0.book'));
        $this->assertNull($resp->json('data.creator_widgets.event.0.book'));
        $this->assertNull($resp->json('data.creator_widgets.tip.0.book'));
        $resp->assertDontSee('wg-hidden-xyz');
        $resp->assertDontSee('wg-draft-xyz');
        $resp->assertDontSee('wg-deleted-xyz');
    }

    public function test_unpublished_widget_rule_is_preserved(): void
    {
        $c = $this->creator();
        $visible = $this->book('wg-unpub-book');
        $this->widget($c, 'announcement', $visible, published: false);

        // Un widget no publicado no se carga (regla propia intacta): su libro no aparece.
        $resp = $this->getJson('/api/users/crea-widgets')->assertOk();
        $this->assertNull($resp->json('data.creator_widgets.announcement'));
        $resp->assertDontSee('wg-unpub-book');
    }

    public function test_bookless_widget_contract_is_stable(): void
    {
        $c = $this->creator();
        $this->widget($c, 'tip', null);

        $this->getJson('/api/users/crea-widgets')
            ->assertOk()
            ->assertJsonPath('data.creator_widgets.tip.0.book', null)
            ->assertJsonPath('data.creator_widgets.tip.0.type', 'tip');
    }
}
