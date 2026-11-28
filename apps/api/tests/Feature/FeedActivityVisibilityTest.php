<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Author;
use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Una actividad del feed no debe exponer metadatos de un libro que ya no es
 * públicamente visible (oculto / borrador / soft-deleted).
 *  - show (público): conserva la actividad con book=null (contrato nullable).
 *  - index (autenticado): EXCLUYE la actividad de libro no visible; conserva las
 *    actividades sin libro.
 */
class FeedActivityVisibilityTest extends TestCase
{
    use RefreshDatabase;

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

    private function activity(User $actor, ?Book $book, string $type = 'reviewed'): Activity
    {
        return Activity::create([
            'user_id' => $actor->id,
            'type' => $type,
            'book_id' => $book?->id,
            'meta' => ['x' => 1],
        ]);
    }

    // ─────────────── show (público) ───────────────

    public function test_show_returns_book_when_visible(): void
    {
        $actor = User::factory()->create();
        $book = $this->book('Visible', 'act-visible');
        $activity = $this->activity($actor, $book);

        $this->getJson("/api/activities/{$activity->id}")
            ->assertOk()
            ->assertJsonPath('data.book.id', $book->id);
    }

    public static function nonPublicProvider(): array
    {
        return [
            'oculto' => [['is_hidden' => true]],
            'borrador' => [['is_published' => false]],
        ];
    }

    /**
     * @dataProvider nonPublicProvider
     */
    public function test_show_hides_book_metadata_when_not_public(array $attrs): void
    {
        $actor = User::factory()->create();
        $book = $this->book('Moderado', 'act-hidden-xyz', $attrs);
        $activity = $this->activity($actor, $book);

        $this->getJson("/api/activities/{$activity->id}")
            ->assertOk()
            ->assertJsonPath('data.book', null)
            ->assertDontSee('act-hidden-xyz');
    }

    public function test_show_hides_book_metadata_when_soft_deleted(): void
    {
        $actor = User::factory()->create();
        $book = $this->book('Borrado', 'act-deleted-xyz');
        $activity = $this->activity($actor, $book);
        $book->delete();

        $this->getJson("/api/activities/{$activity->id}")
            ->assertOk()
            ->assertJsonPath('data.book', null)
            ->assertDontSee('act-deleted-xyz');
    }

    public function test_show_keeps_bookless_activity_unchanged(): void
    {
        $actor = User::factory()->create();
        $activity = $this->activity($actor, null, 'followed');

        $this->getJson("/api/activities/{$activity->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $activity->id)
            ->assertJsonPath('data.book', null);
    }

    public function test_show_protection_applies_to_anonymous_and_authenticated(): void
    {
        $actor = User::factory()->create();
        $book = $this->book('Oculto', 'act-anon-hidden-xyz', ['is_hidden' => true]);
        $activity = $this->activity($actor, $book);

        // Anónimo
        $this->getJson("/api/activities/{$activity->id}")->assertOk()->assertDontSee('act-anon-hidden-xyz');

        // Autenticado (distinto del actor)
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/activities/{$activity->id}")->assertOk()->assertDontSee('act-anon-hidden-xyz');
    }

    // ─────────────── index (autenticado) ───────────────

    public function test_index_excludes_activities_with_non_public_book_but_keeps_others(): void
    {
        $actor = User::factory()->create();
        $visible = $this->book('Visible', 'feed-visible');
        $hidden = $this->book('Oculto', 'feed-hidden-xyz', ['is_hidden' => true]);
        $draft = $this->book('Borrador', 'feed-draft-xyz', ['is_published' => false]);
        $deleted = $this->book('Borrado', 'feed-deleted-xyz');

        $aVisible = $this->activity($actor, $visible);
        $this->activity($actor, $hidden);
        $this->activity($actor, $draft);
        $aDeleted = $this->activity($actor, $deleted);
        $deleted->delete();
        $aBookless = $this->activity($actor, null, 'followed');

        // Viewer distinto del actor → scope discover muestra las del actor.
        Sanctum::actingAs(User::factory()->create());
        $resp = $this->getJson('/api/feed?scope=discover')->assertOk();

        $ids = array_column($resp->json('data'), 'id');
        $this->assertContains($aVisible->id, $ids);
        $this->assertContains($aBookless->id, $ids, 'Una actividad sin libro se conserva.');
        $this->assertNotContains($aDeleted->id, $ids);
        $this->assertCount(2, $ids, 'Solo la de libro visible y la sin libro.');
        $resp->assertDontSee('feed-hidden-xyz');
        $resp->assertDontSee('feed-draft-xyz');
        $resp->assertDontSee('feed-deleted-xyz');
    }
}
