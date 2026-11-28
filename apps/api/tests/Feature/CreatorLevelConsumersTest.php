<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Comment;
use App\Models\CreatorApplication;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Reconciliación con el informe de Codex: consumidores adicionales que serializan
 * creator_level (ReviewResource, CommentResource, CreatorApplicationResource,
 * /creators/books, /admin/uploaded-works, Creator Studio). Demuestra que:
 *   - las consultas a roles/books NO crecen con el nº de filas (sin N+1);
 *   - un select parcial ya NO produce un creator_level incorrecto (override,
 *     featured y verified se resuelven exacto);
 *   - el contrato JSON no cambia.
 */
class CreatorLevelConsumersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
    }

    /** Consultas atribuibles a creator_level (a `books` o `roles`). */
    private function creatorLevelQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $n = collect(DB::getQueryLog())->filter(function ($q) {
            $s = strtolower($q['query']);

            return str_contains($s, 'from "books"')
                || str_contains($s, 'model_has_roles')
                || str_contains($s, 'from "roles"');
        })->count();
        DB::disableQueryLog();

        return $n;
    }

    /** Crea un usuario cuyo creator_level derivado sea exactamente $kind. */
    private function creatorOfKind(string $kind): User
    {
        return match ($kind) {
            // Override explícito distinto del valor que se calcularía (tiene libro
            // publicado → se calcularía 'basic'), para probar que el override manda.
            'override' => tap(
                User::factory()->create([
                    'is_public_profile' => true,
                    'creator_level' => 'featured',
                    'creator_tier' => 'none',
                    'creator_status' => 'none',
                ]),
                fn (User $u) => Book::factory()->create(['creator_id' => $u->id, 'is_published' => true])
            ),
            'featured' => User::factory()->create([
                'is_public_profile' => true,
                'creator_level' => null,
                'creator_tier' => 'featured',
            ]),
            'verified' => tap(
                User::factory()->create([
                    'is_public_profile' => true,
                    'creator_level' => null,
                    'creator_tier' => 'none',
                    'creator_status' => 'approved',
                ]),
                fn (User $u) => $u->assignRole('creator')
            ),
            'basic' => tap(
                User::factory()->create(['is_public_profile' => true, 'creator_level' => null]),
                fn (User $u) => Book::factory()->create(['creator_id' => $u->id, 'is_published' => true])
            ),
            default => User::factory()->create(['is_public_profile' => true, 'creator_level' => null]),
        };
    }

    /** [user_id => creator_level] a partir de una colección serializada con clave 'user'. */
    private function levelsByUser(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            if (isset($row['user']['id'])) {
                $map[$row['user']['id']] = $row['user']['creator_level'] ?? null;
            }
        }

        return $map;
    }

    // ─────────────────────────── Reviews ───────────────────────────

    public function test_reviews_serialize_exact_creator_level_with_partial_select_fixed(): void
    {
        $book = Book::factory()->create();
        $featured = $this->creatorOfKind('featured');
        $verified = $this->creatorOfKind('verified');
        $override = $this->creatorOfKind('override');
        foreach ([$featured, $verified, $override] as $author) {
            Review::factory()->create(['book_id' => $book->id, 'user_id' => $author->id]);
        }

        $levels = $this->levelsByUser(
            $this->getJson("/api/books/{$book->slug}/reviews")->assertOk()->json('data')
        );

        $this->assertSame('featured', $levels[$featured->id]);
        $this->assertSame('verified', $levels[$verified->id]);
        $this->assertSame('featured', $levels[$override->id], 'El override explícito debe mandar sobre el valor calculado.');
    }

    public function test_reviews_creator_level_queries_are_constant(): void
    {
        $book = Book::factory()->create();
        Review::factory()->create(['book_id' => $book->id, 'user_id' => $this->creatorOfKind('verified')->id]);
        $this->getJson("/api/books/{$book->slug}/reviews")->assertOk(); // warmup
        $small = $this->creatorLevelQueries(fn () => $this->getJson("/api/books/{$book->slug}/reviews")->assertOk());

        for ($i = 0; $i < 9; $i++) {
            Review::factory()->create(['book_id' => $book->id, 'user_id' => $this->creatorOfKind('verified')->id]);
        }
        $large = $this->creatorLevelQueries(fn () => $this->getJson("/api/books/{$book->slug}/reviews")->assertOk());

        $this->assertSame($small, $large, "reviews: consultas de creator_level no deben crecer. {$small} vs {$large}");
    }

    // ─────────────────────────── Comentarios de obra / respuestas ───────────────────────────

    public function test_book_comments_serialize_exact_level_and_are_constant(): void
    {
        $book = Book::factory()->create();
        $featured = $this->creatorOfKind('featured');
        $verified = $this->creatorOfKind('verified');
        Comment::factory()->create(['commentable_type' => Book::class, 'commentable_id' => $book->id, 'user_id' => $featured->id]);
        Comment::factory()->create(['commentable_type' => Book::class, 'commentable_id' => $book->id, 'user_id' => $verified->id]);

        $this->getJson("/api/books/{$book->slug}/comments")->assertOk(); // warmup
        $small = $this->creatorLevelQueries(fn () => $this->getJson("/api/books/{$book->slug}/comments")->assertOk());

        $levels = $this->levelsByUser(
            $this->getJson("/api/books/{$book->slug}/comments")->assertOk()->json('data')
        );
        $this->assertSame('featured', $levels[$featured->id]);
        $this->assertSame('verified', $levels[$verified->id]);

        for ($i = 0; $i < 9; $i++) {
            Comment::factory()->create(['commentable_type' => Book::class, 'commentable_id' => $book->id, 'user_id' => $this->creatorOfKind('basic')->id]);
        }
        $large = $this->creatorLevelQueries(fn () => $this->getJson("/api/books/{$book->slug}/comments")->assertOk());

        $this->assertSame($small, $large, "book comments: consultas de creator_level no deben crecer. {$small} vs {$large}");
    }

    public function test_comment_replies_creator_level_queries_are_constant(): void
    {
        $book = Book::factory()->create();
        $parent = Comment::factory()->create([
            'commentable_type' => Book::class, 'commentable_id' => $book->id,
            'user_id' => $this->creatorOfKind('basic')->id,
        ]);
        Comment::factory()->create([
            'commentable_type' => Book::class, 'commentable_id' => $book->id,
            'parent_id' => $parent->id, 'user_id' => $this->creatorOfKind('verified')->id,
        ]);
        $this->getJson("/api/comments/{$parent->id}/replies")->assertOk(); // warmup
        $small = $this->creatorLevelQueries(fn () => $this->getJson("/api/comments/{$parent->id}/replies")->assertOk());

        for ($i = 0; $i < 9; $i++) {
            Comment::factory()->create([
                'commentable_type' => Book::class, 'commentable_id' => $book->id,
                'parent_id' => $parent->id, 'user_id' => $this->creatorOfKind('verified')->id,
            ]);
        }
        $large = $this->creatorLevelQueries(fn () => $this->getJson("/api/comments/{$parent->id}/replies")->assertOk());

        $this->assertSame($small, $large, "replies: consultas de creator_level no deben crecer. {$small} vs {$large}");
    }

    // ─────────────────────────── Admin: creator-applications ───────────────────────────

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function application(User $user): CreatorApplication
    {
        return CreatorApplication::create([
            'user_id' => $user->id,
            'status' => 'pending',
            'display_name' => 'App '.$user->id,
            'bio_long' => str_repeat('bio ', 40),
            'sample_url' => 'https://example.test/sample',
            'genres' => ['fantasia'],
            'languages' => ['es'],
            'why_join' => str_repeat('motivo ', 20),
            'submitted_at' => now(),
        ]);
    }

    public function test_admin_creator_applications_serialize_exact_level_and_status(): void
    {
        $this->admin();
        $featured = $this->creatorOfKind('featured');
        $verified = $this->creatorOfKind('verified');
        $this->application($featured);
        $this->application($verified);

        $levels = $this->levelsByUser(
            $this->getJson('/api/admin/creator-applications?status=all')->assertOk()->json('data')
        );

        // Antes: el select parcial omitía estas columnas → 'none'/nivel incorrecto.
        $this->assertSame('featured', $levels[$featured->id]);
        $this->assertSame('verified', $levels[$verified->id]);
    }

    public function test_admin_creator_applications_creator_level_queries_are_constant(): void
    {
        $this->admin();
        $this->application($this->creatorOfKind('verified'));
        $this->getJson('/api/admin/creator-applications?status=all')->assertOk(); // warmup
        $small = $this->creatorLevelQueries(fn () => $this->getJson('/api/admin/creator-applications?status=all')->assertOk());

        for ($i = 0; $i < 9; $i++) {
            $this->application($this->creatorOfKind('verified'));
        }
        $large = $this->creatorLevelQueries(fn () => $this->getJson('/api/admin/creator-applications?status=all')->assertOk());

        $this->assertSame($small, $large, "creator-applications: consultas de creator_level no deben crecer. {$small} vs {$large}");
    }

    // ─────────────────────────── /creators/books y /admin/uploaded-works: override ───────────────────────────

    public function test_creators_books_honors_explicit_override(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $override = $this->creatorOfKind('override'); // override 'featured', calcularía 'basic'
        $book = Book::factory()->create(['creator_id' => $override->id, 'is_published' => true]);

        $rows = $this->getJson('/api/creators/books')->assertOk()->json('data');
        $found = collect($rows)->firstWhere('id', $book->id);

        $this->assertNotNull($found);
        $this->assertSame('featured', $found['creator']['creator_level'], 'Debe respetar el override, no calcular basic.');
    }

    public function test_admin_uploaded_works_honors_explicit_override(): void
    {
        $this->admin();
        $override = $this->creatorOfKind('override');
        $book = Book::factory()->create(['creator_id' => $override->id, 'is_published' => true]);

        $rows = $this->getJson('/api/admin/uploaded-works')->assertOk()->json('data');
        $found = collect($rows)->firstWhere('id', $book->id);

        $this->assertNotNull($found);
        $this->assertSame('featured', $found['creator']['creator_level']);
    }

    // ─────────────────────────── Creator Studio: comentarios de mis obras ───────────────────────────

    public function test_creator_studio_comments_resolve_featured_and_verified(): void
    {
        // El creador dueño de la obra (autenticado).
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);
        $book = Book::factory()->create(['creator_id' => $owner->id, 'is_published' => true]);

        $featured = $this->creatorOfKind('featured');
        $verified = $this->creatorOfKind('verified');
        Comment::factory()->create(['commentable_type' => Book::class, 'commentable_id' => $book->id, 'user_id' => $featured->id]);
        Comment::factory()->create(['commentable_type' => Book::class, 'commentable_id' => $book->id, 'user_id' => $verified->id]);

        $rows = $this->getJson('/api/me/creator/comments')->assertOk()->json('data');
        $levels = [];
        foreach ($rows as $row) {
            if (isset($row['user']['id'])) {
                $levels[$row['user']['id']] = $row['user']['creator_level'];
            }
        }

        // Antes: el select omitía creator_tier/creator_status → caían a basic/none.
        $this->assertSame('featured', $levels[$featured->id]);
        $this->assertSame('verified', $levels[$verified->id]);
    }
}
