<?php

namespace Tests\Feature;

use App\Models\AdminAlert;
use App\Models\User;
use App\Services\Alerts\AlertCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Centro de alertas administrativas persistente (Fase 4): historial,
 * deduplicación, estados Nueva/Reconocida/Resuelta, auto-resolución desde
 * salud, detector de seguridad y expiración. Solo super_admin.
 */
class AdminAlertCenterTest extends TestCase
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

    private function center(): AlertCenter
    {
        return app(AlertCenter::class);
    }

    // ───────────────── Autorización ─────────────────

    public function test_alert_center_requires_super_admin(): void
    {
        $this->getJson('/api/admin/alerts')->assertUnauthorized();

        Sanctum::actingAs($this->userWithRole('admin'));
        $this->getJson('/api/admin/alerts')->assertForbidden();
        $this->getJson('/api/admin/alerts/summary')->assertForbidden();
    }

    // ───────────────── Dedup + occurrences ─────────────────

    public function test_record_dedupes_open_alert_by_code_and_counts_occurrences(): void
    {
        $center = $this->center();

        $a = $center->record('health.db_slow', 'medium', 'Base de datos', 'BD', 'Latencia alta', null, 'health');
        $b = $center->record('health.db_slow', 'medium', 'Base de datos', 'BD', 'Latencia alta otra vez', null, 'health');

        $this->assertSame($a->id, $b->id); // misma alerta, no una nueva
        $this->assertSame(1, AdminAlert::count());
        $this->assertSame(2, $b->fresh()->occurrences);
    }

    // ───────────────── Estados: nueva → reconocida → resuelta ─────────────────

    public function test_acknowledge_and_resolve_transitions(): void
    {
        Sanctum::actingAs($admin = $this->userWithRole('super_admin'));
        $alert = $this->center()->record('health.cpu_critical', 'critical', 'CPU', 'CPU', 'Saturada', null, 'health');
        $this->assertSame(AdminAlert::STATUS_NEW, $alert->status);

        $this->postJson("/api/admin/alerts/{$alert->id}/acknowledge")
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged');
        $this->assertSame($admin->id, $alert->fresh()->acknowledged_by);

        $this->postJson("/api/admin/alerts/{$alert->id}/resolve")
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');
        $this->assertNotNull($alert->fresh()->resolved_at);
    }

    // ───────────────── Puente desde salud + auto-resolución ─────────────────

    public function test_sync_from_health_records_and_auto_resolves(): void
    {
        $center = $this->center();

        // Primera pasada: dos condiciones activas.
        $center->syncFromHealth([
            ['code' => 'backup_failed', 'severity' => 'critical', 'service' => 'Backups', 'message' => 'Backup falló'],
            ['code' => 'disk_warning', 'severity' => 'warning', 'service' => 'Disco', 'message' => 'Disco al 82%'],
        ]);
        $this->assertSame(2, AdminAlert::whereIn('status', AdminAlert::OPEN_STATUSES)->count());
        // El mapeo de severidad: warning → medium, critical → critical.
        $this->assertSame('critical', AdminAlert::where('code', 'health.backup_failed')->first()->severity);
        $this->assertSame('medium', AdminAlert::where('code', 'health.disk_warning')->first()->severity);
        // Trae acción recomendada del catálogo.
        $this->assertNotNull(AdminAlert::where('code', 'health.backup_failed')->first()->recommended_action);

        // Segunda pasada: el backup se recuperó (ya no está activo) → auto-resuelto.
        $center->syncFromHealth([
            ['code' => 'disk_warning', 'severity' => 'warning', 'service' => 'Disco', 'message' => 'Disco al 82%'],
        ]);
        $this->assertSame('resolved', AdminAlert::where('code', 'health.backup_failed')->first()->status);
        $this->assertSame(1, AdminAlert::whereIn('status', AdminAlert::OPEN_STATUSES)->count());
    }

    // ───────────────── Seguridad: ráfaga de logins fallidos ─────────────────

    public function test_security_detector_raises_and_resolves_failed_login_burst(): void
    {
        config(['alerts.security.failed_login_threshold' => 5]);
        $center = $this->center();

        // Bajo umbral: sin alerta.
        AlertCenter::recordFailedLogin();
        AlertCenter::recordFailedLogin();
        $center->syncSecurity();
        $this->assertDatabaseMissing('admin_alerts', ['code' => 'security.failed_login_burst', 'status' => 'new']);

        // Supera el umbral → alerta de seguridad alta.
        for ($i = 0; $i < 6; $i++) {
            AlertCenter::recordFailedLogin();
        }
        $center->syncSecurity();
        $alert = AdminAlert::where('code', 'security.failed_login_burst')->first();
        $this->assertNotNull($alert);
        $this->assertSame('high', $alert->severity);
        $this->assertSame('security', $alert->source);

        // La condición baja (nueva ventana vacía) → se resuelve.
        Cache::flush();
        $center->syncSecurity();
        $this->assertSame('resolved', $alert->fresh()->status);
    }

    // ───────────────── Filtros + estructura ─────────────────

    public function test_index_filters_by_status_and_severity_and_shape(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));
        $center = $this->center();
        $center->record('health.a', 'critical', 'API', 'API', 'x', null, 'health');
        $center->record('health.b', 'low', 'Logs', 'Logs', 'y', null, 'health');
        // Aísla el filtro: suprime el auto-sync en vivo del endpoint (throttle).
        Cache::add('alerts:sync:lock', 1, now()->addSeconds(60));

        $this->getJson('/api/admin/alerts?severity=critical')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonStructure(['data' => [['id', 'code', 'severity', 'service', 'title', 'message', 'status', 'source', 'occurrences', 'first_seen_at', 'last_seen_at']], 'meta']);

        $this->getJson('/api/admin/alerts?status=open')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_summary_counts_open_and_critical(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));
        $this->center()->record('health.x', 'critical', 'API', 'API', 'x', null, 'health');
        Cache::add('alerts:sync:lock', 1, now()->addSeconds(60));

        $this->getJson('/api/admin/alerts/summary')
            ->assertOk()
            ->assertJsonPath('data.open', 1)
            ->assertJsonPath('data.critical_open', 1);
    }

    // ───────────────── Expiración / poda del historial ─────────────────

    public function test_prune_deletes_only_old_resolved_alerts(): void
    {
        config(['alerts.retention.resolved_days' => 30]);

        $old = AdminAlert::create([
            'code' => 'health.old', 'severity' => 'low', 'service' => 'API', 'title' => 'API',
            'message' => 'x', 'status' => 'resolved', 'source' => 'health', 'occurrences' => 1,
            'first_seen_at' => now()->subDays(100), 'last_seen_at' => now()->subDays(100),
            'resolved_at' => now()->subDays(60),
        ]);
        $recentResolved = AdminAlert::create([
            'code' => 'health.recent', 'severity' => 'low', 'service' => 'API', 'title' => 'API',
            'message' => 'x', 'status' => 'resolved', 'source' => 'health', 'occurrences' => 1,
            'first_seen_at' => now()->subDays(5), 'last_seen_at' => now()->subDays(5),
            'resolved_at' => now()->subDays(2),
        ]);
        $open = $this->center()->record('health.open', 'high', 'API', 'API', 'x', null, 'health');

        $deleted = $this->center()->prune();

        $this->assertSame(1, $deleted);
        $this->assertDatabaseMissing('admin_alerts', ['id' => $old->id]);
        $this->assertDatabaseHas('admin_alerts', ['id' => $recentResolved->id]);
        $this->assertDatabaseHas('admin_alerts', ['id' => $open->id]);
    }

    // ───────────────── No expone secretos ─────────────────

    public function test_alerts_response_has_no_secrets_or_traces(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));
        $this->center()->record('health.db_down', 'critical', 'Base de datos', 'BD', 'No responde', null, 'health');

        $body = $this->getJson('/api/admin/alerts')->assertOk()->getContent();
        $this->assertStringNotContainsString('"trace"', $body);
        $this->assertStringNotContainsString('password', $body);
    }
}
