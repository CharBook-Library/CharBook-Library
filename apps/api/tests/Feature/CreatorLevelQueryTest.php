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
 * Elimina el N+1 del accesor creator_level en listados, SIN cambiar su semántica
 * (sigue siendo derivado; el valor es idéntico). El accesor reutiliza datos ya
 * cargados (roles + published_books_as_creator_exists via withExists con el mismo
 * filtro is_published=true); los recursos individuales caen a un fallback que
 * consulta y devuelve el mismo valor.
 */
class CreatorLevelQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
    }

    /** Nº de consultas vinculadas a creator_level (a `books` o a `roles`). */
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

    private function basicCreator(int $n): User
    {
        $u = User::factory()->create(['username' => "bc_{$n}", 'is_public_profile' => true, 'creator_level' => null]);
        Book::factory()->create(['creator_id' => $u->id, 'is_published' => true]);

        return $u;
    }

    // ─────────── Consultas de creator_level constantes (no N+1) ───────────

    public function test_followers_creator_level_queries_are_constant(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $target = User::factory()->create(['username' => 'tgt', 'is_public_profile' => true]);
        $target->followers()->attach($this->basicCreator(1)->id);
        $this->getJson('/api/users/tgt/followers')->assertOk(); // warmup (cachés únicas)
        $small = $this->creatorLevelQueries(fn () => $this->getJson('/api/users/tgt/followers')->assertOk());

        for ($i = 2; $i <= 13; $i++) {
            $target->followers()->attach($this->basicCreator($i)->id);
        }
        $large = $this->creatorLevelQueries(fn () => $this->getJson('/api/users/tgt/followers')->assertOk());

        $this->assertSame($small, $large, "followers: consultas de creator_level no deben crecer con los resultados. {$small} vs {$large}");
    }

    public function test_creators_directory_creator_level_queries_are_constant(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->basicCreator(1);
        $this->getJson('/api/creators')->assertOk(); // warmup (cachés únicas)
        $small = $this->creatorLevelQueries(fn () => $this->getJson('/api/creators')->assertOk());

        for ($i = 2; $i <= 13; $i++) {
            $this->basicCreator($i);
        }
        $large = $this->creatorLevelQueries(fn () => $this->getJson('/api/creators')->assertOk());

        $this->assertSame($small, $large, "creators: consultas de creator_level no deben crecer con los resultados. {$small} vs {$large}");
    }

    public function test_admin_users_creator_level_queries_are_constant(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        Sanctum::actingAs($admin);

        $this->basicCreator(1);
        $this->getJson('/api/admin/users')->assertOk(); // warmup (cachés únicas)
        $small = $this->creatorLevelQueries(fn () => $this->getJson('/api/admin/users')->assertOk());

        for ($i = 2; $i <= 13; $i++) {
            $this->basicCreator($i);
        }
        $large = $this->creatorLevelQueries(fn () => $this->getJson('/api/admin/users')->assertOk());

        $this->assertSame($small, $large, "admin/users: consultas de creator_level no deben crecer con los resultados. {$small} vs {$large}");
    }

    // ─────────── Ramas del accesor: valor exacto (semántica preservada) ───────────

    public function test_creator_level_branches_return_exact_values(): void
    {
        // Override explícito manda aunque no tenga libros.
        $explicit = User::factory()->create(['creator_level' => 'verified']);
        $this->assertSame('verified', $explicit->creator_level);

        // creator_tier featured.
        $featured = User::factory()->create(['creator_level' => null, 'creator_tier' => 'featured']);
        $this->assertSame('featured', $featured->creator_level);

        // approved + rol creator → verified (aunque no tenga libros publicados).
        $approved = User::factory()->create(['creator_level' => null, 'creator_status' => 'approved']);
        $approved->assignRole('creator');
        $this->assertSame('verified', $approved->fresh()->creator_level);

        // Con libro publicado → basic.
        $withBook = User::factory()->create(['creator_level' => null]);
        Book::factory()->create(['creator_id' => $withBook->id, 'is_published' => true]);
        $this->assertSame('basic', $withBook->creator_level);

        // Sin libro → none.
        $plain = User::factory()->create(['creator_level' => null]);
        $this->assertSame('none', $plain->creator_level);
    }

    public function test_unpublished_book_does_not_raise_creator_level_to_basic(): void
    {
        $u = User::factory()->create(['creator_level' => null]);
        Book::factory()->create(['creator_id' => $u->id, 'is_published' => false]);

        $this->assertSame('none', $u->creator_level, 'Un libro NO publicado no debe elevar a basic.');
    }

    // ─────────── Precarga → 0 consultas; fallback → correcto ───────────

    public function test_accessor_runs_no_queries_when_data_is_preloaded(): void
    {
        // Un creador "basic" (libro publicado, no aprobado): rama books-exists.
        $basic = $this->basicCreator(99);
        // Un "verified" (aprobado + rol): rama roles.
        $verified = User::factory()->create(['creator_level' => null, 'creator_status' => 'approved']);
        $verified->assignRole('creator');

        foreach ([$basic->id, $verified->id] as $id) {
            $loaded = User::withCreatorLevelData()->find($id);
            $q = $this->creatorLevelQueries(function () use ($loaded) {
                $loaded->creator_level; // acceso al accesor
            });
            $this->assertSame(0, $q, 'Con roles y published_books_as_creator_exists cargados, el accesor no debe consultar.');
        }

        // El valor precargado coincide con el derivado.
        $this->assertSame('basic', User::withCreatorLevelData()->find($basic->id)->creator_level);
        $this->assertSame('verified', User::withCreatorLevelData()->find($verified->id)->creator_level);
    }

    public function test_accessor_fallback_queries_and_returns_correct_value_without_preload(): void
    {
        $basic = $this->basicCreator(50);

        $fresh = User::find($basic->id); // sin precarga
        $queries = $this->creatorLevelQueries(function () use ($fresh) {
            $this->assertSame('basic', $fresh->creator_level);
        });

        $this->assertGreaterThanOrEqual(1, $queries, 'Sin precarga, el fallback debe consultar (y dar el valor correcto).');
    }
}
