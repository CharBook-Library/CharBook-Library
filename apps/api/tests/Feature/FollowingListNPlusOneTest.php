<?php

namespace Tests\Feature;

use App\Http\Resources\UserCardResource;
use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Elimina el N+1 de isFollowing() en los listados de usuarios y creadores.
 *
 * Antes: UserCardResource / la serialización de creadores ejecutaba un EXISTS
 * contra `follows` por cada fila (`viewer->isFollowing($u)`) → el nº de consultas
 * a `follows` crecía con el nº de resultados. Ahora el controlador precalcula el
 * conjunto de seguidos con UNA consulta (`User::markFollowedBy`) y la
 * serialización lo lee en memoria.
 *
 * La prueba cuenta EXCLUSIVAMENTE las consultas contra la tabla `follows` (no el
 * total), porque otras consultas legítimas por fila pueden variar
 * independientemente de este fix (p. ej. el accesor creator_level consulta
 * `books`). El nº de consultas a `follows` debe ser CONSTANTE entre un conjunto
 * pequeño y uno grande.
 *
 * /users/search usa el mismo UserCardResource; no se prueba por HTTP aquí porque
 * su filtro `ILIKE` es de PostgreSQL y la suite corre en SQLite. Queda validado
 * vía followers/following (misma resource y mismo mecanismo de marcado).
 */
class FollowingListNPlusOneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'creator', 'guard_name' => 'web']);
    }

    /** Nº de consultas SQL que tocan la tabla `follows` durante $callback. */
    private function followQueryCount(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains(strtolower($q['query']), 'follows'))
            ->count();
        DB::disableQueryLog();

        return $count;
    }

    // ─────────── Consultas a `follows` constantes (no N+1 de isFollowing) ───────────

    public function test_followers_list_follow_queries_are_constant(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $target = User::factory()->create(['username' => 'objetivo', 'is_public_profile' => true]);

        $first = User::factory()->create();
        $target->followers()->attach($first->id);
        $viewer->following()->attach($first->id);
        $small = $this->followQueryCount(fn () => $this->getJson('/api/users/objetivo/followers')->assertOk());

        for ($i = 0; $i < 12; $i++) {
            $u = User::factory()->create();
            $target->followers()->attach($u->id);
            if ($i % 2 === 0) {
                $viewer->following()->attach($u->id);
            }
        }
        $large = $this->followQueryCount(fn () => $this->getJson('/api/users/objetivo/followers')->assertOk());

        $this->assertSame($small, $large, "followers: las consultas a follows no deben crecer con los resultados (era N+1). {$small} vs {$large}");
    }

    public function test_following_list_follow_queries_are_constant(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $target = User::factory()->create(['username' => 'objetivo2', 'is_public_profile' => true]);

        $first = User::factory()->create();
        $target->following()->attach($first->id);
        $viewer->following()->attach($first->id);
        $small = $this->followQueryCount(fn () => $this->getJson('/api/users/objetivo2/following')->assertOk());

        for ($i = 0; $i < 12; $i++) {
            $u = User::factory()->create();
            $target->following()->attach($u->id);
            if ($i % 2 === 0) {
                $viewer->following()->attach($u->id);
            }
        }
        $large = $this->followQueryCount(fn () => $this->getJson('/api/users/objetivo2/following')->assertOk());

        $this->assertSame($small, $large, "following: las consultas a follows no deben crecer con los resultados. {$small} vs {$large}");
    }

    public function test_creators_directory_follow_queries_are_constant(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);

        $this->makeBasicCreator(1, $viewer, follow: true);
        $small = $this->followQueryCount(fn () => $this->getJson('/api/creators')->assertOk());

        for ($i = 2; $i <= 12; $i++) {
            $this->makeBasicCreator($i, $viewer, follow: $i % 3 === 0);
        }
        $large = $this->followQueryCount(fn () => $this->getJson('/api/creators')->assertOk());

        $this->assertSame($small, $large, "creators: las consultas a follows no deben crecer con los resultados. {$small} vs {$large}");
    }

    // ─────────────── Correctitud (is_following / is_me) ───────────────

    public function test_is_following_and_is_me_are_correct_for_a_partial_follow_set(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $target = User::factory()->create(['username' => 'objetivo3', 'is_public_profile' => true]);

        // El viewer sigue al target → aparece en la lista de followers del target
        // (una sola fila en follows; no duplicar vía followers()->attach).
        $viewer->following()->attach($target->id);

        $followed = User::factory()->create();
        $notFollowed = User::factory()->create();
        $target->followers()->attach([$followed->id, $notFollowed->id]);
        $viewer->following()->attach($followed->id); // sigue a uno, al otro no

        $byId = collect(
            $this->getJson('/api/users/objetivo3/followers')->assertOk()->json('data')
        )->keyBy('id');

        $this->assertTrue($byId[$followed->id]['is_following']);
        $this->assertFalse($byId[$notFollowed->id]['is_following']);
        $this->assertTrue($byId[$viewer->id]['is_me']);
        $this->assertFalse($byId[$viewer->id]['is_following']);
        $this->assertFalse($byId[$followed->id]['is_me']);
    }

    public function test_unauthenticated_list_returns_all_is_following_false(): void
    {
        $target = User::factory()->create(['username' => 'objetivo4', 'is_public_profile' => true]);
        $target->followers()->attach([
            User::factory()->create()->id,
            User::factory()->create()->id,
        ]);

        $data = $this->getJson('/api/users/objetivo4/followers')->assertOk()->json('data');

        $this->assertNotEmpty($data);
        foreach ($data as $row) {
            $this->assertFalse($row['is_following']);
            $this->assertFalse($row['is_me']);
        }
    }

    // ─────────────── Contrato JSON sin cambios ───────────────

    public function test_user_card_contract_shape_is_unchanged(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $target = User::factory()->create(['username' => 'objetivo5', 'is_public_profile' => true]);
        $target->followers()->attach(User::factory()->create()->id);

        $this->getJson('/api/users/objetivo5/followers')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'name', 'username', 'avatar', 'bio', 'is_following', 'is_me', 'creator_level']],
            ]);
    }

    public function test_creators_contract_includes_is_following_and_is_me(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $this->makeBasicCreator(1, $viewer, follow: true);

        $this->getJson('/api/creators')
            ->assertOk()
            ->assertJsonStructure([
                'basic' => [['id', 'name', 'username', 'stats' => ['followers', 'books'], 'is_following', 'is_me']],
            ]);
    }

    // ─────────────── Estado transitorio no persistible ───────────────

    public function test_transient_follow_flag_is_never_persisted(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create();
        $viewer->following()->attach($target->id);

        User::markFollowedBy(collect([$target]), $viewer);

        // 1) Se marcó el estado de seguimiento.
        $this->assertTrue($target->viewerIsFollowing);
        // La marca NO entra en los atributos ni ensucia el modelo.
        $this->assertArrayNotHasKey('viewer_is_following', $target->getAttributes());
        $this->assertArrayNotHasKey('viewerIsFollowing', $target->getAttributes());
        $this->assertFalse($target->isDirty(), 'La marca no debe dejar el modelo dirty.');

        // 2) Se modifica un campo legítimo y 3) se guarda sin intentar persistir la marca.
        $updateSql = null;
        DB::listen(function ($q) use (&$updateSql) {
            if (str_starts_with(strtolower(ltrim($q->sql)), 'update')) {
                $updateSql = strtolower($q->sql);
            }
        });
        $target->name = 'Nombre Legitimo Nuevo';
        $target->save();

        // 4) La columna transitoria no aparece en el UPDATE.
        $this->assertNotNull($updateSql, 'Se esperaba un UPDATE.');
        $this->assertStringNotContainsString('viewer_is_following', $updateSql);
        $this->assertStringNotContainsString('viewerisfollowing', $updateSql);
        $this->assertStringContainsString('"name"', $updateSql);

        // 5) is_following sigue correcto tras el save; el campo legítimo persistió.
        $this->assertTrue($target->viewerIsFollowing);
        $this->assertSame('Nombre Legitimo Nuevo', $target->fresh()->name);
    }

    // ─────────────── Mecanismo compartido (cobertura de /users/search) ───────────────

    /**
     * /users/search usa ILIKE (PostgreSQL) y no corre por HTTP en SQLite, pero
     * comparte el mismo mecanismo: el controlador llama User::markFollowedBy y
     * luego UserCardResource::collection. Esta prueba valida ese mecanismo: tras
     * marcar, la serialización de la colección NO consulta follows por fila y el
     * valor de is_following es correcto.
     */
    public function test_marked_user_card_collection_serializes_without_follow_queries(): void
    {
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $followed = User::factory()->create();
        $others = User::factory()->count(6)->create();
        $viewer->following()->attach($followed->id);

        $users = collect([$followed])->concat($others);
        User::markFollowedBy($users, $viewer); // 1 consulta (fuera de la medición)

        $followQueries = 0;
        DB::listen(function ($q) use (&$followQueries) {
            if (str_contains(strtolower($q->sql), 'follows')) {
                $followQueries++;
            }
        });

        $payload = UserCardResource::collection($users)
            ->response(request())
            ->getData(true);

        $this->assertSame(0, $followQueries, 'La serialización de la colección marcada no debe consultar follows.');

        $byId = collect($payload['data'])->keyBy('id');
        $this->assertTrue($byId[$followed->id]['is_following']);
        foreach ($others as $o) {
            $this->assertFalse($byId[$o->id]['is_following']);
        }
    }

    // ─────────────── Helpers ───────────────

    private function makeBasicCreator(int $n, User $viewer, bool $follow): User
    {
        $creator = User::factory()->create([
            'username' => "creador_basico_{$n}",
            'is_public_profile' => true,
            'creator_level' => null,
        ]);
        Book::factory()->create(['creator_id' => $creator->id, 'is_published' => true]);
        if ($follow) {
            $viewer->following()->attach($creator->id);
        }

        return $creator;
    }
}
