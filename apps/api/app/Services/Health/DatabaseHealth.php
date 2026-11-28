<?php

namespace App\Services\Health;

use Illuminate\Support\Facades\DB;

/**
 * Métricas profundas de PostgreSQL para el panel de salud (producción).
 *
 * Todo es SOLO LECTURA sobre pg_catalog / pg_stat_* y cada consulta está
 * aislada: si una falla (p. ej. por permisos en un hosting gestionado) las
 * demás siguen devolviendo datos. NUNCA se expone el texto de las consultas
 * de los usuarios ni datos personales — solo contadores y ratios agregados.
 *
 * Solo aplica a PostgreSQL; con otro driver devuelve ['supported' => false].
 */
class DatabaseHealth
{
    public function metrics(): array
    {
        if (config('database.default') !== 'pgsql') {
            return ['supported' => false, 'driver' => config('database.default')];
        }

        $warnPct = (float) config('health.postgres.connections_warning_pct', 75);
        $critPct = (float) config('health.postgres.connections_critical_pct', 90);

        $data = [
            'supported' => true,
            'driver' => 'pgsql',
            'connections' => ['used' => null, 'max' => null, 'used_pct' => null, 'status' => 'ok'],
            'size' => ['bytes' => null, 'pretty' => null],
            'cache_hit_ratio' => null,
            'index_hit_ratio' => null,
            'deadlocks' => null,
            'rollback_ratio' => null,
            'slow_active_queries' => null,
            'largest_tables' => [],
            'status' => 'ok',
        ];

        // ── Conexiones usadas vs máximo ──
        $this->guard(function () use (&$data, $warnPct, $critPct) {
            $row = DB::selectOne(
                'SELECT (SELECT count(*) FROM pg_stat_activity) AS used,
                        (SELECT setting::int FROM pg_settings WHERE name = ?) AS max',
                ['max_connections']
            );
            $used = (int) ($row->used ?? 0);
            $max = (int) ($row->max ?? 0);
            $pct = $max > 0 ? round($used / $max * 100, 1) : null;
            $data['connections'] = [
                'used' => $used,
                'max' => $max,
                'used_pct' => $pct,
                'status' => $pct === null ? 'ok'
                    : ($pct >= $critPct ? 'critical' : ($pct >= $warnPct ? 'warning' : 'ok')),
            ];
        });

        // ── Tamaño de la base ──
        $this->guard(function () use (&$data) {
            $row = DB::selectOne(
                'SELECT pg_database_size(current_database()) AS bytes,
                        pg_size_pretty(pg_database_size(current_database())) AS pretty'
            );
            $data['size'] = ['bytes' => (int) ($row->bytes ?? 0), 'pretty' => $row->pretty ?? null];
        });

        // ── Ratios de acierto de cache + índices + deadlocks + rollbacks ──
        $this->guard(function () use (&$data) {
            $row = DB::selectOne(
                'SELECT sum(blks_hit) AS hit, sum(blks_read) AS read,
                        sum(deadlocks) AS deadlocks, sum(xact_commit) AS commits,
                        sum(xact_rollback) AS rollbacks
                 FROM pg_stat_database WHERE datname = current_database()'
            );
            $hit = (int) ($row->hit ?? 0);
            $read = (int) ($row->read ?? 0);
            $data['cache_hit_ratio'] = ($hit + $read) > 0 ? round($hit / ($hit + $read) * 100, 2) : null;
            $data['deadlocks'] = (int) ($row->deadlocks ?? 0);
            $commits = (int) ($row->commits ?? 0);
            $rollbacks = (int) ($row->rollbacks ?? 0);
            $data['rollback_ratio'] = ($commits + $rollbacks) > 0
                ? round($rollbacks / ($commits + $rollbacks) * 100, 2) : null;
        });

        $this->guard(function () use (&$data) {
            $row = DB::selectOne(
                'SELECT sum(idx_blks_hit) AS hit, sum(idx_blks_read) AS read FROM pg_statio_user_indexes'
            );
            $hit = (int) ($row->hit ?? 0);
            $read = (int) ($row->read ?? 0);
            $data['index_hit_ratio'] = ($hit + $read) > 0 ? round($hit / ($hit + $read) * 100, 2) : null;
        });

        // ── Consultas activas lentas (proxy de "consultas lentas" SIN exponer su texto) ──
        $this->guard(function () use (&$data) {
            $seconds = (int) config('health.postgres.slow_query_seconds', 5);
            $row = DB::selectOne(
                "SELECT count(*) AS c FROM pg_stat_activity
                 WHERE state = 'active' AND query_start IS NOT NULL
                   AND now() - query_start > (? || ' seconds')::interval
                   AND pid <> pg_backend_pid()",
                [$seconds]
            );
            $data['slow_active_queries'] = (int) ($row->c ?? 0);
        });

        // ── Tablas más grandes (nombre + tamaño total; sin datos de filas) ──
        $this->guard(function () use (&$data) {
            $rows = DB::select(
                "SELECT relname AS name, pg_total_relation_size(relid) AS bytes,
                        pg_size_pretty(pg_total_relation_size(relid)) AS pretty
                 FROM pg_stat_user_tables ORDER BY pg_total_relation_size(relid) DESC LIMIT 6"
            );
            $data['largest_tables'] = array_map(fn ($r) => [
                'name' => $r->name,
                'bytes' => (int) $r->bytes,
                'pretty' => $r->pretty,
            ], $rows);
        });

        // ── Estado agregado del componente PostgreSQL ──
        $warnRatio = (float) config('health.postgres.cache_hit_warning_pct', 90);
        $connStatus = $data['connections']['status'];
        $cacheLow = $data['cache_hit_ratio'] !== null && $data['cache_hit_ratio'] < $warnRatio;
        $data['status'] = $connStatus === 'critical' ? 'critical'
            : ($connStatus === 'warning' || $cacheLow ? 'warning' : 'ok');

        return $data;
    }

    /** Ejecuta una consulta de métrica de forma aislada: su fallo no tumba el resto. */
    private function guard(\Closure $fn): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            // Métrica no disponible (permisos/hosting gestionado): se queda en null.
        }
    }
}
