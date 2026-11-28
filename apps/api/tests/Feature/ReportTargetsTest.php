<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityComment;
use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Notification;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportTargetsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['reader', 'moderator', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    public function test_list_says_which_book_was_reported(): void
    {
        $book = $this->book(['title' => 'Cuentos de la selva']);
        $this->report('book', $book->id);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.0.target.label', 'Obra')
            ->assertJsonPath('data.0.target.title', 'Cuentos de la selva')
            ->assertJsonPath('data.0.target.url', '/libro/'.$book->slug)
            ->assertJsonPath('data.0.target.status', 'Publicada')
            ->assertJsonPath('data.0.target.owner', null)
            ->assertJsonPath('data.0.target.can.warn', false)
            ->assertJsonPath('data.0.target.can.hide', true);
    }

    public function test_chapter_reports_are_shown_and_can_be_moderated(): void
    {
        $creator = User::factory()->create();
        $book = $this->book(['title' => 'Mi serie', 'creator_id' => $creator->id]);
        $chapter = Chapter::create(['book_id' => $book->id, 'number' => 3, 'title' => 'La tormenta', 'body' => 'Texto', 'is_published' => true]);
        $report = $this->report('chapter', $chapter->id);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.0.target.label', 'Capítulo')
            ->assertJsonPath('data.0.target.title', 'La tormenta')
            ->assertJsonPath('data.0.target.context', 'Capítulo 3 de «Mi serie»')
            ->assertJsonPath('data.0.target.url', '/libro/'.$book->slug.'/capitulo/3')
            ->assertJsonPath('data.0.target.owner.id', $creator->id)
            ->assertJsonPath('data.0.target.can.warn', true);

        $this->patchJson("/api/admin/reports/{$report->id}/resolve", [
            'resolution_action' => 'hide',
            'resolution_notes' => 'Capítulo con contenido indebido.',
        ])
            ->assertOk()
            ->assertJsonPath('effect.executed', true)
            ->assertJsonPath('data.target.status', 'Borrador');

        $this->assertFalse($chapter->fresh()->is_published);

        $second = $this->report('chapter', $chapter->id);
        $this->patchJson("/api/admin/reports/{$second->id}/resolve", [
            'resolution_action' => 'warn',
            'resolution_notes' => 'Advertencia por el capítulo.',
        ])->assertOk()->assertJsonPath('effect.executed', true);

        $this->assertTrue(Notification::where('user_id', $creator->id)->where('type', 'moderation_warning')->exists());
    }

    public function test_book_comment_report_shows_the_text_and_delete_keeps_counters(): void
    {
        $author = User::factory()->create(['username' => 'lectora']);
        $book = $this->book(['title' => 'Novela']);
        $parent = Comment::create(['user_id' => User::factory()->create()->id, 'commentable_type' => Book::class, 'commentable_id' => $book->id, 'body' => 'Raíz']);
        $parent->forceFill(['replies_count' => 1])->save();
        $reply = Comment::create(['user_id' => $author->id, 'commentable_type' => Book::class, 'commentable_id' => $book->id, 'parent_id' => $parent->id, 'body' => "Compra seguidores aquí\nhttp://spam.test"]);
        $report = $this->report('comment', $reply->id);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.0.target.label', 'Comentario')
            ->assertJsonPath('data.0.target.title', 'Comentario de @lectora')
            ->assertJsonPath('data.0.target.excerpt', "Compra seguidores aquí\nhttp://spam.test")
            ->assertJsonPath('data.0.target.context', 'En «Novela»')
            ->assertJsonPath('data.0.target.owner.username', 'lectora');

        $this->getJson("/api/admin/reports/{$report->id}")
            ->assertOk()
            ->assertJsonMissingPath('target.preview.raw')
            ->assertJsonPath('target.preview.author', 'lectora');

        $this->patchJson("/api/admin/reports/{$report->id}/resolve", [
            'resolution_action' => 'delete',
            'resolution_notes' => 'Spam con enlaces.',
        ])->assertOk()->assertJsonPath('data.target.deleted', true);

        $this->assertSoftDeleted('comments', ['id' => $reply->id]);
        $this->assertSame(0, $parent->fresh()->replies_count);
    }

    public function test_community_comment_reports_never_touch_book_comments(): void
    {
        $book = $this->book();
        $owner = User::factory()->create();
        $activity = Activity::create(['user_id' => $owner->id, 'type' => 'post', 'comments_count' => 1]);
        $community = ActivityComment::create(['activity_id' => $activity->id, 'user_id' => $owner->id, 'body' => 'Insulto en Comunidad']);
        $bookComment = Comment::create(['user_id' => $owner->id, 'commentable_type' => Book::class, 'commentable_id' => $book->id, 'body' => 'Comentario normal']);
        $bookComment->forceFill(['id' => $community->id])->save();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/reports', ['target_type' => 'activity_comment', 'target_id' => $community->id, 'reason' => 'abuse'])
            ->assertCreated();

        $report = Report::latest('id')->first();
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.0.target.label', 'Comentario en Comunidad')
            ->assertJsonPath('data.0.target.excerpt', 'Insulto en Comunidad');

        $this->patchJson("/api/admin/reports/{$report->id}/resolve", [
            'resolution_action' => 'delete',
            'resolution_notes' => 'Insulto a otro usuario.',
        ])->assertOk()->assertJsonPath('effect.executed', true);

        $this->assertDatabaseMissing('activity_comments', ['id' => $community->id]);
        $this->assertSame(0, $activity->fresh()->comments_count);
        $this->assertNotSoftDeleted('comments', ['id' => $bookComment->id]);
    }

    public function test_review_and_user_reports_are_described(): void
    {
        $writer = User::factory()->create(['username' => 'critico', 'name' => 'Crítico']);
        $book = $this->book(['title' => 'Poemas']);
        $review = Review::create(['user_id' => $writer->id, 'book_id' => $book->id, 'rating' => 1, 'title' => 'Malísimo', 'comment' => 'No lo lean']);
        $this->report('review', $review->id);
        $this->report('user', $writer->id);
        Sanctum::actingAs($this->admin);

        $rows = collect($this->getJson('/api/admin/reports')->assertOk()->json('data'))->keyBy('target_type');

        $this->assertSame('Reseña', $rows['review']['target']['label']);
        $this->assertSame('Malísimo', $rows['review']['target']['title']);
        $this->assertSame(1, $rows['review']['target']['rating']);
        $this->assertSame('En «Poemas»', $rows['review']['target']['context']);
        $this->assertSame('Usuario', $rows['user']['target']['label']);
        $this->assertSame('/u/critico', $rows['user']['target']['url']);
        $this->assertTrue($rows['user']['target']['can']['warn']);
        $this->assertFalse($rows['user']['target']['can']['delete']);
    }

    public function test_deleted_and_missing_targets_are_flagged(): void
    {
        $book = $this->book(['title' => 'Borrada']);
        $book->delete();
        $this->report('book', $book->id);
        $this->report('comment', 999999);
        Sanctum::actingAs($this->admin);

        $rows = collect($this->getJson('/api/admin/reports')->assertOk()->json('data'))->keyBy('target_type');

        $this->assertTrue($rows['book']['target']['deleted']);
        $this->assertSame('Eliminada', $rows['book']['target']['status']);
        $this->assertNull($rows['book']['target']['url']);
        $this->assertSame(['warn' => false, 'hide' => false, 'delete' => false], $rows['book']['target']['can']);
        $this->assertFalse($rows['comment']['target']['exists']);
        $this->assertSame('Contenido no encontrado', $rows['comment']['target']['title']);
    }

    public function test_reports_for_missing_content_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/reports', ['target_type' => 'book', 'target_id' => 424242, 'reason' => 'spam'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_id');

        $chapter = Chapter::create(['book_id' => $this->book()->id, 'number' => 1, 'title' => 'Uno', 'body' => 'Texto', 'is_published' => true]);
        $this->postJson('/api/reports', ['target_type' => 'chapter', 'target_id' => $chapter->id, 'reason' => 'spam', 'details' => 'Publicidad'])
            ->assertCreated();
        $this->postJson('/api/reports', ['target_type' => 'chapter', 'target_id' => $chapter->id, 'reason' => 'spam'])
            ->assertStatus(429);
    }

    private function report(string $type, int $id): Report
    {
        return Report::create([
            'reporter_id' => User::factory()->create()->id,
            'target_type' => $type,
            'target_id' => $id,
            'reason' => 'spam',
            'status' => Report::STATUS_OPEN,
        ]);
    }

    private function book(array $attrs = []): Book
    {
        $author = Author::create(['name' => 'Autora', 'slug' => 'autora-'.str()->random(8)]);

        return Book::create(array_merge([
            'author_id' => $author->id,
            'title' => 'Libro de prueba',
            'slug' => 'libro-'.str()->random(8),
            'access_type' => 'free',
            'is_published' => true,
            'is_hidden' => false,
            'file_type' => 'epub',
        ], $attrs));
    }
}
