<?php

namespace Tests\Feature;

use App\Models\Anthology;
use App\Models\CreatorApplication;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Elimina el N+1 de los tres count() por fila de CreatorApplicationResource
 * (reviews_count / anthologies_count / followers_count) mediante withCount en el
 * listado admin, sin cargar las colecciones completas ni cambiar el contrato.
 */
class CreatorApplicationCountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
    }

    /** Nº de consultas que tocan alguna de las tablas dadas (count() por fila). */
    private function queriesTouching(array $tables, callable $cb): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $cb();
        $n = collect(DB::getQueryLog())->filter(function ($q) use ($tables) {
            $s = strtolower($q['query']);
            foreach ($tables as $t) {
                // Nombre entrecomillado: capta `from "tabla"` y `inner join "tabla"`
                // (followers es belongsToMany → su FROM es users con join a follows).
                if (str_contains($s, '"'.$t.'"')) {
                    return true;
                }
            }

            return false;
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

    /** Usuario con exactamente $r reviews, $a anthologies y $f followers. */
    private function userWith(int $r, int $a, int $f): User
    {
        $u = User::factory()->create();
        if ($r > 0) {
            Review::factory()->count($r)->create(['user_id' => $u->id]);
        }
        for ($i = 0; $i < $a; $i++) {
            Anthology::create(['user_id' => $u->id, 'title' => "Ant {$u->id}-{$i}", 'is_public' => (bool) ($i % 2)]);
        }
        if ($f > 0) {
            $u->followers()->attach(User::factory()->count($f)->create()->pluck('id')->all());
        }

        return $u;
    }

    // ─────────────── Constancia (sin N+1) ───────────────

    public function test_counts_queries_are_constant_across_row_count(): void
    {
        $this->admin();
        $tables = ['reviews', 'anthologies', 'follows'];

        $this->application($this->userWith(2, 1, 3));
        $this->getJson('/api/admin/creator-applications?status=all')->assertOk(); // warmup
        $small = $this->queriesTouching($tables, fn () => $this->getJson('/api/admin/creator-applications?status=all')->assertOk());

        for ($i = 0; $i < 9; $i++) {
            $this->application($this->userWith(2, 1, 3));
        }
        $large = $this->queriesTouching($tables, fn () => $this->getJson('/api/admin/creator-applications?status=all')->assertOk());

        $this->assertSame($small, $large, "Los count() de reviews/anthologies/follows no deben crecer por fila. {$small} vs {$large}");
    }

    // ─────────────── Valores exactos ───────────────

    public function test_each_count_is_exact_including_zero(): void
    {
        $this->admin();
        $zero = $this->userWith(0, 0, 0);
        $many = $this->userWith(3, 2, 4);
        $this->application($zero);
        $this->application($many);

        $byUser = collect($this->getJson('/api/admin/creator-applications?status=all')->assertOk()->json('data'))
            ->keyBy(fn ($row) => $row['user']['id']);

        $z = $byUser[$zero->id]['user'];
        $this->assertSame(0, $z['reviews_count']);
        $this->assertSame(0, $z['anthologies_count']);
        $this->assertSame(0, $z['followers_count']);

        $m = $byUser[$many->id]['user'];
        $this->assertSame(3, $m['reviews_count']);
        $this->assertSame(2, $m['anthologies_count']);
        $this->assertSame(4, $m['followers_count']);
    }

    public function test_two_users_get_their_respective_counts(): void
    {
        $this->admin();
        $a = $this->userWith(5, 0, 1);
        $b = $this->userWith(1, 3, 0);
        $this->application($a);
        $this->application($b);

        $byUser = collect($this->getJson('/api/admin/creator-applications?status=all')->assertOk()->json('data'))
            ->keyBy(fn ($row) => $row['user']['id']);

        $this->assertSame([5, 0, 1], [
            $byUser[$a->id]['user']['reviews_count'],
            $byUser[$a->id]['user']['anthologies_count'],
            $byUser[$a->id]['user']['followers_count'],
        ]);
        $this->assertSame([1, 3, 0], [
            $byUser[$b->id]['user']['reviews_count'],
            $byUser[$b->id]['user']['anthologies_count'],
            $byUser[$b->id]['user']['followers_count'],
        ]);
    }

    // ─────────────── withCount cuenta lo mismo que count() ───────────────

    public function test_withcount_matches_live_count_semantics(): void
    {
        $u = $this->userWith(4, 3, 2);

        $loaded = User::withCount(['reviews', 'anthologies', 'followers'])->find($u->id);

        $this->assertSame($u->reviews()->count(), $loaded->reviews_count);
        $this->assertSame($u->anthologies()->count(), $loaded->anthologies_count);
        $this->assertSame($u->followers()->count(), $loaded->followers_count);
    }

    // ─────────────── Colecciones NO cargadas, solo contadas ───────────────

    public function test_relations_are_counted_not_fully_loaded(): void
    {
        $this->application($this->userWith(3, 2, 4));

        $app = CreatorApplication::query()
            ->with(['user' => fn ($q) => $q->withCount(['reviews', 'anthologies', 'followers'])])
            ->first();

        $this->assertFalse($app->user->relationLoaded('reviews'), 'reviews no debe cargarse completa.');
        $this->assertFalse($app->user->relationLoaded('anthologies'), 'anthologies no debe cargarse completa.');
        $this->assertFalse($app->user->relationLoaded('followers'), 'followers no debe cargarse completa.');
        $this->assertSame(3, $app->user->reviews_count);
        $this->assertSame(2, $app->user->anthologies_count);
        $this->assertSame(4, $app->user->followers_count);
    }

    // ─────────────── Contrato JSON: mismas claves/tipos, sin alias internos ───────────────

    public function test_json_contract_and_no_internal_aliases(): void
    {
        $this->admin();
        $this->application($this->userWith(2, 1, 1));

        $user = $this->getJson('/api/admin/creator-applications?status=all')->assertOk()->json('data.0.user');

        $this->assertSame([
            'id', 'name', 'username', 'email', 'avatar', 'created_at',
            'reviews_count', 'anthologies_count', 'followers_count',
            'creator_status', 'creator_tier', 'creator_level',
        ], array_keys($user));
        foreach (['reviews_count', 'anthologies_count', 'followers_count'] as $k) {
            $this->assertIsInt($user[$k]);
        }
        // Ningún alias interno filtrado.
        $this->assertArrayNotHasKey('published_books_as_creator_exists', $user);
        $this->assertArrayNotHasKey('roles', $user);
    }

    // ─────────────── Recurso individual: fallback correcto ───────────────

    public function test_individual_resource_keeps_correct_counts(): void
    {
        $this->admin();
        $app = $this->application($this->userWith(3, 2, 4));

        $user = $this->getJson("/api/admin/creator-applications/{$app->id}")->assertOk()->json('data.user');

        $this->assertSame(3, $user['reviews_count']);
        $this->assertSame(2, $user['anthologies_count']);
        $this->assertSame(4, $user['followers_count']);
    }
}
