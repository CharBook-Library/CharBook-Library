<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Dashboard ejecutivo (/api/admin/dashboard): centro de control agregado.
 * Solo staff (admin/super_admin); conteos accionables; cacheado y tolerante.
 */
class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['reader', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        config(['cache.default' => 'array']);
        Cache::clear();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_dashboard_requires_admin(): void
    {
        $this->getJson('/api/admin/dashboard')->assertUnauthorized();

        Sanctum::actingAs($this->userWithRole('reader'));
        $this->getJson('/api/admin/dashboard')->assertForbidden();
    }

    public function test_dashboard_returns_full_control_center_structure(): void
    {
        Sanctum::actingAs($this->userWithRole('admin'));

        $this->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'system' => ['status', 'components', 'active_alerts', 'critical_alerts'],
                    'users' => ['total', 'online_now', 'new_today', 'new_7d', 'new_30d', 'suspended'],
                    'content' => ['books_total', 'books_published', 'books_pending_review', 'authors_total', 'categories_total'],
                    'moderation' => ['reports_open', 'creator_applications_pending', 'works_pending_review'],
                    'monetization' => ['active_subscriptions', 'past_due_subscriptions', 'revenue_today_usd', 'revenue_30d_usd', 'payouts_pending', 'payouts_failed'],
                    'engagement' => ['views_total', 'downloads_total', 'reads_valid_7d'],
                    'trends' => ['new_users_by_day', 'revenue_by_day'],
                    'recent_admin_actions',
                    'generated_at',
                ],
            ]);
    }

    public function test_dashboard_surfaces_actionable_pending_items(): void
    {
        Sanctum::actingAs($this->userWithRole('admin'));

        // Reportes abiertos + en revisión = 2 accionables; resuelto no cuenta.
        $reporter = User::factory()->create();
        foreach (['open', 'in_review', 'resolved'] as $status) {
            DB::table('reports')->insert([
                'reporter_id' => $reporter->id,
                'target_type' => 'book',
                'target_id' => 1,
                'reason' => 'spam',
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Obras en revisión.
        $author = DB::table('authors')->insertGetId([
            'name' => 'Autor', 'slug' => 'autor-x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['review', 'review', 'published'] as $i => $sub) {
            DB::table('books')->insert([
                'title' => "Libro {$i}", 'slug' => "libro-{$i}", 'author_id' => $author,
                'submission_status' => $sub, 'is_published' => $sub === 'published',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $data = $this->getJson('/api/admin/dashboard')->assertOk()->json('data');

        $this->assertSame(2, $data['moderation']['reports_open']);
        $this->assertSame(2, $data['moderation']['works_pending_review']);
        $this->assertSame(2, $data['content']['books_pending_review']);
        $this->assertSame(1, $data['content']['books_published']);
    }

    public function test_dashboard_counts_new_users_and_trends(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));

        // 3 usuarios nuevos hoy (además del admin actual).
        User::factory()->count(3)->create(['created_at' => now()]);
        // 1 usuario antiguo (fuera de la ventana de 7 días).
        User::factory()->create(['created_at' => now()->subDays(20)]);

        $data = $this->getJson('/api/admin/dashboard')->assertOk()->json('data');

        $this->assertGreaterThanOrEqual(4, $data['users']['new_today']); // 3 + admin
        $this->assertCount(14, $data['trends']['new_users_by_day']);
        $this->assertArrayHasKey('date', $data['trends']['new_users_by_day'][0]);
        $this->assertArrayHasKey('count', $data['trends']['new_users_by_day'][0]);
    }

    public function test_dashboard_embeds_system_health_status_labels_only(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));

        $response = $this->getJson('/api/admin/dashboard')->assertOk();

        // Estado del sistema presente como etiquetas, sin internals sensibles.
        $this->assertContains(
            $response->json('data.system.status'),
            ['ok', 'warning', 'degraded', 'critical', 'unknown']
        );
        $this->assertIsArray($response->json('data.system.components'));
        // El dashboard NO filtra mensajes de error crudos ni credenciales.
        $this->assertStringNotContainsString('"trace"', $response->getContent());
        $this->assertStringNotContainsString('password', $response->getContent());
    }

    public function test_dashboard_is_cached_between_requests(): void
    {
        Sanctum::actingAs($this->userWithRole('admin'));

        $first = $this->getJson('/api/admin/dashboard')->assertOk()->json('data.generated_at');
        // Nuevo usuario tras el primer cálculo: no debe reflejarse mientras el cache viva.
        User::factory()->create();
        $second = $this->getJson('/api/admin/dashboard')->assertOk()->json('data.generated_at');

        $this->assertSame($first, $second); // mismo generated_at ⇒ vino del cache
    }
}
