<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Comment;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `Entitlements::isPremiumPlus()` resuelve el plan con
 * `UnlockService::activePlan()`, que consulta `subscriptions` POR USUARIO.
 * Lo llaman `ReviewResource`, `CommentResource`, `ActivityResource` y
 * `ActivityCommentResource` una vez por FILA, así que el coste crecía
 * linealmente con el tamaño del listado.
 *
 * Estas pruebas miden consultas reales con 1, 10 y 50 filas: si el N+1 vuelve,
 * el presupuesto se rompe y fallan.
 */
class EntitlementsQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private Book $libro;

    protected function setUp(): void
    {
        parent::setUp();

        $autor = Author::create(['name' => 'Autor QA', 'slug' => 'autor-qa']);
        $this->libro = Book::create([
            'title' => 'Obra medida',
            'slug' => 'obra-medida',
            'description' => 'x',
            'author_id' => $autor->id,
            'file_type' => 'epub',
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'is_hidden' => false,
        ]);
    }

    /** Cuenta las consultas reales que ejecuta una petición. */
    private function consultasDe(callable $peticion): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $peticion();

        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    private function sembrarResenas(int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $usuario = User::factory()->create();
            Review::create([
                'user_id' => $usuario->id,
                'book_id' => $this->libro->id,
                'rating' => 5,
                'body' => "reseña {$i}",
            ]);
        }
    }

    private function sembrarComentarios(int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $usuario = User::factory()->create();
            Comment::create([
                'user_id' => $usuario->id,
                'commentable_type' => Book::class,
                'commentable_id' => $this->libro->id,
                'body' => "comentario {$i}",
            ]);
        }
    }

    // ═══════════════ Reseñas ═══════════════

    public function test_review_listing_does_not_grow_its_query_count_per_row(): void
    {
        $this->sembrarResenas(1);
        $con1 = $this->consultasDe(fn () => $this->getJson("/api/books/{$this->libro->slug}/reviews")->assertOk());

        $this->sembrarResenas(9);   // 10 en total
        $con10 = $this->consultasDe(fn () => $this->getJson("/api/books/{$this->libro->slug}/reviews")->assertOk());

        $this->sembrarResenas(40);  // 50 en total
        $con50 = $this->consultasDe(fn () => $this->getJson("/api/books/{$this->libro->slug}/reviews")->assertOk());

        $this->assertSame($con1, $con50, sprintf(
            'El número de consultas debe ser CONSTANTE. Medido: 1 fila=%d, 10 filas=%d, 50 filas=%d.',
            $con1, $con10, $con50,
        ));
    }

    // ═══════════════ Comentarios ═══════════════

    public function test_comment_listing_does_not_grow_its_query_count_per_row(): void
    {
        $this->sembrarComentarios(1);
        $con1 = $this->consultasDe(fn () => $this->getJson("/api/books/{$this->libro->slug}/comments")->assertOk());

        $this->sembrarComentarios(9);
        $con10 = $this->consultasDe(fn () => $this->getJson("/api/books/{$this->libro->slug}/comments")->assertOk());

        $this->sembrarComentarios(40);
        $con50 = $this->consultasDe(fn () => $this->getJson("/api/books/{$this->libro->slug}/comments")->assertOk());

        $this->assertSame($con1, $con50, sprintf(
            'El número de consultas debe ser CONSTANTE. Medido: 1 fila=%d, 10 filas=%d, 50 filas=%d.',
            $con1, $con10, $con50,
        ));
    }

    // ═══════════════ El plan sigue siendo correcto ═══════════════

    /**
     * El batching no puede volverse permisivo: la relación precargada lleva el
     * filtro canónico dentro, así que una suscripción cancelada o caducada NO
     * puede colarse como plan activo.
     */
    public function test_batched_plan_resolution_still_respects_the_canonical_filter(): void
    {
        $premium = User::factory()->create();
        $caducado = User::factory()->create();

        \App\Models\Subscription::create([
            'user_id' => $premium->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);
        \App\Models\Subscription::create([
            'user_id' => $caducado->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'current_period_end' => now()->subDay(), // ya venció
        ]);

        foreach ([$premium, $caducado] as $i => $usuario) {
            Review::create([
                'user_id' => $usuario->id,
                'book_id' => $this->libro->id,
                'rating' => 5,
                'body' => "reseña {$i}",
            ]);
        }

        $json = $this->getJson("/api/books/{$this->libro->slug}/reviews")->assertOk()->json('data');

        $porUsuario = [];
        foreach ($json as $fila) {
            $porUsuario[$fila['user']['id']] = $fila['user']['is_premium_plus'] ?? null;
        }

        $this->assertTrue($porUsuario[$premium->id], 'La suscripción vigente sí da Plus.');
        $this->assertFalse($porUsuario[$caducado->id], 'La caducada NO puede dar Plus.');
    }
}
