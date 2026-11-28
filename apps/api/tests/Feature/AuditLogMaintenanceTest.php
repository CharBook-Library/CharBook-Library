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
 * Mantenimiento del registro de auditoría (borrado selectivo, purga por
 * antigüedad y vaciado total) + purga de métricas de rendimiento de la API.
 * Solo super_admin; cada borrado queda re-auditado.
 */
class AuditLogMaintenanceTest extends TestCase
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

    private function seedLog(string $action, ?int $daysAgo = 0): int
    {
        return DB::table('admin_audit_logs')->insertGetId([
            'admin_id' => null,
            'action' => $action,
            'entity_type' => 'test',
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    // ───────────────── Autorización ─────────────────

    public function test_maintenance_requires_super_admin(): void
    {
        $this->deleteJson('/api/admin/audit-logs', ['ids' => [1]])->assertUnauthorized();

        Sanctum::actingAs($this->userWithRole('admin'));
        $this->deleteJson('/api/admin/audit-logs', ['ids' => [1]])->assertForbidden();
        $this->deleteJson('/api/admin/audit-logs/all', ['confirm' => 'ELIMINAR_AUDITORIA'])->assertForbidden();
        $this->deleteJson('/api/admin/audit-logs/older-than/30')->assertForbidden();
        $this->postJson('/api/admin/system/metrics/clear')->assertForbidden();
    }

    // ───────────────── Borrado selectivo ─────────────────

    public function test_delete_selected_removes_only_chosen_entries_and_is_audited(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));

        $keep = $this->seedLog('books.publish');
        $a = $this->seedLog('reports.resolve');
        $b = $this->seedLog('users.suspend');

        $this->deleteJson('/api/admin/audit-logs', ['ids' => [$a, $b]])
            ->assertOk()
            ->assertJsonPath('deleted', 2);

        $this->assertDatabaseHas('admin_audit_logs', ['id' => $keep]);
        $this->assertDatabaseMissing('admin_audit_logs', ['id' => $a]);
        $this->assertDatabaseMissing('admin_audit_logs', ['id' => $b]);
        // El borrado quedó re-auditado.
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'audit.delete_selected']);
    }

    public function test_delete_selected_validates_ids(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));

        $this->deleteJson('/api/admin/audit-logs', [])->assertUnprocessable();
        $this->deleteJson('/api/admin/audit-logs', ['ids' => ['x']])->assertUnprocessable();
    }

    // ───────────────── Purga por antigüedad ─────────────────

    public function test_purge_older_than_removes_only_old_entries(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));

        $old = $this->seedLog('books.publish', 90);
        $recent = $this->seedLog('reports.resolve', 5);

        $this->deleteJson('/api/admin/audit-logs/older-than/30')
            ->assertOk()
            ->assertJsonPath('deleted', 1);

        $this->assertDatabaseMissing('admin_audit_logs', ['id' => $old]);
        $this->assertDatabaseHas('admin_audit_logs', ['id' => $recent]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'audit.purge_old']);
    }

    public function test_purge_rejects_out_of_range_days(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));

        $this->deleteJson('/api/admin/audit-logs/older-than/3')->assertStatus(422);
        $this->deleteJson('/api/admin/audit-logs/older-than/400')->assertStatus(422);
    }

    // ───────────────── Vaciado total (confirmación + motivo + reautenticación) ─────────────────

    public function test_delete_all_requires_confirmation_reason_and_reauth(): void
    {
        $admin = User::factory()->create(['password' => bcrypt('super-secret')]);
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);
        $this->seedLog('books.publish');

        // Falta todo → 422 sobre confirm, reason y password.
        $this->deleteJson('/api/admin/audit-logs/all', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm', 'reason', 'password']);

        // Confirmación + motivo pero SIN contraseña (o incorrecta) → 422.
        $this->deleteJson('/api/admin/audit-logs/all', [
            'confirm' => 'ELIMINAR_AUDITORIA',
            'reason' => 'Limpieza trimestral aprobada',
            'password' => 'contraseña-incorrecta',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        // Motivo demasiado corto → 422.
        $this->deleteJson('/api/admin/audit-logs/all', [
            'confirm' => 'ELIMINAR_AUDITORIA',
            'reason' => 'corto',
            'password' => 'super-secret',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'books.publish']);

        // Todo correcto → vacía y deja solo el rastro de la propia purga con el motivo.
        $this->deleteJson('/api/admin/audit-logs/all', [
            'confirm' => 'ELIMINAR_AUDITORIA',
            'reason' => 'Limpieza trimestral aprobada por dirección',
            'password' => 'super-secret',
        ])->assertOk();

        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'books.publish']);
        $this->assertSame(1, DB::table('admin_audit_logs')->count());
        $row = DB::table('admin_audit_logs')->where('action', 'audit.delete_all')->first();
        $this->assertNotNull($row);
        $this->assertStringContainsString('Limpieza trimestral aprobada', $row->reason);
    }

    /** Cuenta solo-Google (sin contraseña): no se le exige password, sí confirmación+motivo. */
    public function test_delete_all_for_passwordless_admin_skips_password_but_needs_reason(): void
    {
        $admin = User::factory()->create(['password' => null]);
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);
        $this->seedLog('books.publish');

        $this->deleteJson('/api/admin/audit-logs/all', ['confirm' => 'ELIMINAR_AUDITORIA'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->deleteJson('/api/admin/audit-logs/all', [
            'confirm' => 'ELIMINAR_AUDITORIA',
            'reason' => 'Cuenta sin contraseña, confirmada por escrito',
        ])->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'audit.delete_all']);
    }

    // ───────────────── Filtros de consulta ─────────────────

    public function test_index_filters_by_ip_entity_and_admin_email(): void
    {
        $admin = User::factory()->create(['email' => 'jefe@charbook.test']);
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);

        DB::table('admin_audit_logs')->insert([
            'admin_id' => $admin->id, 'action' => 'books.publish', 'entity_type' => 'book',
            'entity_id' => 42, 'ip' => '203.0.113.5', 'created_at' => now(),
        ]);
        DB::table('admin_audit_logs')->insert([
            'admin_id' => null, 'action' => 'reports.resolve', 'entity_type' => 'report',
            'entity_id' => 99, 'ip' => '198.51.100.7', 'created_at' => now(),
        ]);

        $this->getJson('/api/admin/audit-logs?ip=203.0.113.5')
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.entity_id', 42);

        $this->getJson('/api/admin/audit-logs?entity_id=99')
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', 'reports.resolve');

        $this->getJson('/api/admin/audit-logs?admin_email=jefe@charbook')
            ->assertOk()->assertJsonPath('meta.total', 1);
    }

    // ───────────────── Exportación ─────────────────

    public function test_export_csv_returns_download_and_is_audited(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));
        $this->seedLog('books.publish');

        $res = $this->get('/api/admin/audit-logs/export?format=csv');
        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('auditoria_', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.csv', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('books.publish', $res->streamedContent());

        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'audit.export']);
    }

    public function test_csv_export_neutralizes_spreadsheet_formulas(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));
        DB::table('admin_audit_logs')->insert([
            'admin_id' => null,
            'action' => 'books.publish',
            'entity_type' => 'book',
            'entity_label' => '=HYPERLINK("https://attacker.invalid","Abrir")',
            'reason' => '@SUM(1+1)',
            'created_at' => now(),
        ]);

        $content = $this->get('/api/admin/audit-logs/export?format=csv')
            ->assertOk()
            ->streamedContent();
        $lines = preg_split('/\r\n|\n|\r/', trim($content));
        $row = str_getcsv($lines[1]);

        $this->assertSame("'=HYPERLINK(\"https://attacker.invalid\",\"Abrir\")", $row[7]);
        $this->assertSame("'@SUM(1+1)", $row[9]);
    }

    public function test_csv_export_handles_every_dangerous_prefix_and_preserves_safe_values(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));
        $cases = [
            101 => ['=1+1', "'=1+1"],
            102 => ['+SUM(1,2)', "'+SUM(1,2)"],
            103 => ['-10+20', "'-10+20"],
            104 => ['@SUM(A1:A2)', "'@SUM(A1:A2)"],
            105 => ["\t=1+1", "'\t=1+1"],
            106 => ["\r=1+1", "'\r=1+1"],
            107 => ['Texto normal', 'Texto normal'],
            108 => ['12345', '12345'],
            109 => ['', ''],
            110 => [null, ''],
            111 => ['   =SUM(1,2)', "'   =SUM(1,2)"],
        ];

        foreach ($cases as $entityId => [$input]) {
            DB::table('admin_audit_logs')->insert([
                'admin_id' => null,
                'action' => "csv.case.{$entityId}",
                'entity_type' => 'test',
                'entity_id' => $entityId,
                'entity_label' => $input,
                'created_at' => now()->addSeconds($entityId),
            ]);
        }

        $content = $this->get('/api/admin/audit-logs/export?format=csv')
            ->assertOk()
            ->streamedContent();
        $rows = collect($this->parseCsv($content))->keyBy(fn (array $row) => (int) $row[6]);

        foreach ($cases as $entityId => [, $expected]) {
            $this->assertSame((string) $entityId, $rows[$entityId][6]);
            $this->assertSame($expected, $rows[$entityId][7]);
        }
    }

    public function test_csv_export_neutralizes_every_exported_text_column(): void
    {
        $admin = $this->userWithRole('super_admin');
        Sanctum::actingAs($admin);
        DB::table('users')->where('id', $admin->id)->update([
            'name' => '=ADMIN()',
            'email' => '+admin@example.test',
        ]);
        DB::table('admin_audit_logs')->insert([
            'admin_id' => $admin->id,
            'action' => '-10+20',
            'entity_type' => '@SUM(A1:A2)',
            'entity_id' => 901,
            'entity_label' => "\tLABEL",
            'ip' => "\r127.0.0.1",
            'reason' => '  =REASON()',
            'created_at' => now(),
        ]);

        $content = $this->get('/api/admin/audit-logs/export?format=csv&entity_id=901')
            ->assertOk()
            ->streamedContent();
        $row = $this->parseCsv($content)[0];

        $this->assertSame("'=ADMIN()", $row[2]);
        $this->assertSame("'+admin@example.test", $row[3]);
        $this->assertSame("'-10+20", $row[4]);
        $this->assertSame("'@SUM(A1:A2)", $row[5]);
        $this->assertSame('901', $row[6]);
        $this->assertSame("'\tLABEL", $row[7]);
        $this->assertSame("'\r127.0.0.1", $row[8]);
        $this->assertSame("'  =REASON()", $row[9]);
    }

    public function test_export_json_respects_filters(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));
        $this->seedLog('books.publish');
        $this->seedLog('reports.resolve');

        $res = $this->getJson('/api/admin/audit-logs/export?format=json&action=books')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.action', 'books.publish');
    }

    public function test_export_requires_super_admin(): void
    {
        Sanctum::actingAs($this->userWithRole('admin'));
        $this->get('/api/admin/audit-logs/export')->assertForbidden();
    }

    // ───────────────── Purga de métricas de rendimiento ─────────────────

    public function test_clear_metrics_wipes_request_counters_and_is_audited(): void
    {
        Sanctum::actingAs($this->userWithRole('super_admin'));

        $day = now()->format('Y-m-d');
        Cache::put("metrics:req:{$day}", 123, 3600);
        Cache::put("metrics:req:{$day}:5xx", 4, 3600);
        Cache::put("metrics:req:{$day}:b0", 50, 3600);
        Cache::put(\App\Http\Middleware\RecordRequestMetrics::LAST_5XX_KEY, [['path' => '/x']], 3600);
        Cache::put(\App\Http\Middleware\RecordRequestMetrics::SLOW_REQ_KEY, [['path' => '/y']], 3600);

        $this->postJson('/api/admin/system/metrics/clear')->assertOk();

        $this->assertNull(Cache::get("metrics:req:{$day}"));
        $this->assertNull(Cache::get("metrics:req:{$day}:5xx"));
        $this->assertNull(Cache::get("metrics:req:{$day}:b0"));
        $this->assertNull(Cache::get(\App\Http\Middleware\RecordRequestMetrics::LAST_5XX_KEY));
        $this->assertNull(Cache::get(\App\Http\Middleware\RecordRequestMetrics::SLOW_REQ_KEY));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'system.clear_metrics']);

        // El panel de salud sigue respondiendo con métricas en cero.
        $this->getJson('/api/admin/system/health')
            ->assertOk()
            ->assertJsonPath('data.requests.today.total', 0);
    }

    /** @return array<int, array<int, string|null>> */
    private function parseCsv(string $content): array
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $content);
        rewind($stream);

        $header = fgetcsv($stream);
        $this->assertIsArray($header);
        $this->assertCount(10, $header);

        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            if ($row !== [null]) {
                $rows[] = $row;
            }
        }
        fclose($stream);

        return $rows;
    }
}
