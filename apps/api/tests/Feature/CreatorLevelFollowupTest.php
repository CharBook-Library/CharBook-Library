<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Follow-up de consistencia de creator_level (observaciones de la revisión):
 *  - Detalle admin de obra (show) respeta el override explícito.
 *  - El CASE/EXISTS de Creator Studio ignora libros soft-deleted (como el accesor).
 *  - El accesor no reconsulta en accesos repetidos con datos precargados.
 *  - El alias interno published_books_as_creator_exists no se filtra en toArray().
 */
class CreatorLevelFollowupTest extends TestCase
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

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        Sanctum::actingAs($admin);

        return $admin;
    }

    // ─────────────── PROBLEMA 1 — detalle admin de obra ───────────────

    public function test_admin_uploaded_work_detail_honors_explicit_override(): void
    {
        $this->admin();

        // Override explícito 'basic' PERO también approved + rol creator (que sin el
        // override se calcularía 'verified'). El override debe mandar.
        $creator = User::factory()->create([
            'creator_level' => 'basic',
            'creator_status' => 'approved',
        ]);
        $creator->assignRole('creator');
        $work = Book::factory()->create(['creator_id' => $creator->id, 'is_published' => true]);

        $data = $this->getJson("/api/admin/uploaded-works/{$work->id}")->assertOk()->json('data');

        $this->assertSame('basic', $data['creator']['creator_level'], 'El override basic debe mandar sobre verified.');
        // Ninguna clave interna publicada en el creador.
        $this->assertArrayNotHasKey('published_books_as_creator_exists', $data['creator']);
        $this->assertArrayNotHasKey('roles', $data['creator']);
    }

    // ─────────────── PROBLEMA 2 — soft delete en Creator Studio followers ───────────────

    private function studioFollowerLevel(User $me, int $followerId): string
    {
        $rows = $this->getJson('/api/me/creator/followers')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $followerId);
        $this->assertNotNull($row, 'El seguidor debe aparecer en la lista.');

        return $row['creator_level'];
    }

    public function test_studio_followers_active_published_book_is_basic(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);
        $f = User::factory()->create(['creator_level' => null]);
        Book::factory()->create(['creator_id' => $f->id, 'is_published' => true]);
        $me->followers()->attach($f->id);

        $level = $this->studioFollowerLevel($me, $f->id);

        $this->assertSame('basic', $level);
        $this->assertSame($f->fresh()->creator_level, $level, 'Debe coincidir con el accesor canónico.');
    }

    public function test_studio_followers_soft_deleted_book_is_not_basic(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);
        $f = User::factory()->create(['creator_level' => null]);
        $book = Book::factory()->create(['creator_id' => $f->id, 'is_published' => true]);
        $book->delete(); // soft delete
        $me->followers()->attach($f->id);

        $level = $this->studioFollowerLevel($me, $f->id);

        $this->assertNotSame('basic', $level, 'Un libro soft-deleted no debe elevar a basic.');
        $this->assertSame('none', $level);
        $this->assertSame($f->fresh()->creator_level, $level, 'Debe producir el mismo nivel que el accesor canónico.');
    }

    public function test_studio_followers_draft_book_is_not_basic(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);
        $f = User::factory()->create(['creator_level' => null]);
        Book::factory()->create(['creator_id' => $f->id, 'is_published' => false]);
        $me->followers()->attach($f->id);

        $level = $this->studioFollowerLevel($me, $f->id);

        $this->assertNotSame('basic', $level, 'Un borrador no debe elevar a basic.');
        $this->assertSame('none', $level);
    }

    // ─────────────── OBSERVACIÓN BAJA 1 — accesos repetidos sin SQL extra ───────────────

    public function test_creator_level_runs_no_queries_on_repeated_access_when_preloaded(): void
    {
        $basic = User::factory()->create(['creator_level' => null]);
        Book::factory()->create(['creator_id' => $basic->id, 'is_published' => true]);

        $loaded = User::withCreatorLevelData()->find($basic->id);

        $q = $this->creatorLevelQueries(function () use ($loaded) {
            $loaded->creator_level;
            $loaded->creator_level;
            $loaded->creator_level; // 3 accesos consecutivos
        });

        $this->assertSame(0, $q, 'Con roles y published_books_as_creator_exists precargados, no debe consultar en accesos repetidos.');
        $this->assertSame('basic', $loaded->creator_level);
    }

    // ─────────────── OBSERVACIÓN BAJA 2 — alias interno no serializado ───────────────

    public function test_internal_alias_is_not_exposed_in_generic_serialization(): void
    {
        $u = User::factory()->create(['creator_level' => null]);
        Book::factory()->create(['creator_id' => $u->id, 'is_published' => true]);

        $loaded = User::withCreatorLevelData()->find($u->id);

        // El alias existe como atributo interno (lo consume el accesor)...
        $this->assertArrayHasKey('published_books_as_creator_exists', $loaded->getAttributes());

        // ...pero NUNCA debe aparecer en una serialización genérica.
        $this->assertArrayNotHasKey('published_books_as_creator_exists', $loaded->toArray());
        $this->assertStringNotContainsString('published_books_as_creator_exists', $loaded->toJson());

        // El accesor sigue funcionando usando el alias oculto (sin consultar).
        $this->assertSame('basic', $loaded->creator_level);
    }
}
