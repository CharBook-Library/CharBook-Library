<?php

namespace App\Services\Alerts;

use App\Contracts\AlertChannel;
use App\Models\AdminAlert;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Centro de alertas administrativas: persistencia, ciclo de vida e historial.
 *
 * NO detecta condiciones (eso vive en Salud del sistema y en los hooks de
 * seguridad). Aquí se registran con deduplicación por `code`, se llevan por
 * los estados Nueva → Reconocida → Resuelta, se guarda el historial y se
 * empujan (solo las nuevas) a los canales externos configurados.
 */
class AlertCenter
{
    /** Contador de logins fallidos por ventana (para el detector de seguridad). */
    public const FAILED_LOGIN_PREFIX = 'security:failed_logins:';

    // Acciones recomendadas por código de salud (qué hacer cuando salta).
    private const HEALTH_ACTIONS = [
        'db_down' => 'Verifica que PostgreSQL esté arriba y acepte conexiones; revisa credenciales y disco.',
        'db_slow' => 'Revisa consultas lentas e índices; considera PgBouncer si hay saturación de conexiones.',
        'pg_connections_critical' => 'Cierra conexiones ociosas o añade PgBouncer; sube max_connections con cuidado.',
        'cache_down' => 'Revisa el store de cache (Redis/BD). Afecta sesiones, métricas y rate limiting.',
        'storage_down' => 'Comprueba permisos y espacio del disco de storage; las subidas están rotas.',
        'disk_critical' => 'Libera espacio o amplía el volumen de inmediato; el sistema puede dejar de escribir.',
        'cpu_critical' => 'Identifica el proceso que satura la CPU; escala verticalmente o reparte carga.',
        'memory_critical' => 'Revisa fugas o picos de memoria; escala RAM o reduce workers concurrentes.',
        'backup_failed' => 'Ejecuta el runbook de backups y reintenta; un backup fallido rompe la recuperación.',
        'backup_stale' => 'Verifica el scheduler de backups; no hay copia reciente para restaurar.',
        'queue_critical' => 'Arranca/reinicia los workers de cola; hay trabajos atascados.',
        'worker_missing' => 'Levanta queue:work (Supervisor/systemd); los jobs no se procesan.',
        'scheduler_missing' => 'Revisa el cron/timer del scheduler; las tareas programadas no corren.',
        'meili_down' => 'Reinicia Meilisearch; la búsqueda instantánea está caída (hay fallback lento).',
        'stripe_down' => 'Verifica el estado de Stripe y las claves; los cobros pueden estar caídos.',
        'security.failed_login_burst' => 'Revisa IPs y cuentas objetivo; considera bloqueo temporal o CAPTCHA reforzado.',
    ];

    /**
     * Registra o actualiza una alerta. Deduplicación: si ya hay una abierta
     * con el mismo `code`, se refresca (last_seen, occurrences, severidad y
     * mensaje) sin volver a notificar; si no, se crea Nueva y se despacha.
     */
    public function record(
        string $code,
        string $severity,
        string $service,
        string $title,
        string $message,
        ?string $action = null,
        string $source = 'health',
        ?array $context = null,
    ): AdminAlert {
        $existing = AdminAlert::where('code', $code)
            ->whereIn('status', AdminAlert::OPEN_STATUSES)
            ->first();

        if ($existing) {
            $escalated = $this->severityRank($severity) > $this->severityRank($existing->severity);
            $existing->update([
                'last_seen_at' => now(),
                'occurrences' => $existing->occurrences + 1,
                'severity' => $severity,
                'service' => $service,
                'title' => $title,
                'message' => $message,
                'recommended_action' => $action,
                'context' => $context,
            ]);

            // Si escaló de severidad, se vuelve a empujar a canales externos.
            if ($escalated) {
                $this->dispatch($existing->fresh());
            }

            return $existing;
        }

        $alert = AdminAlert::create([
            'code' => $code,
            'severity' => $severity,
            'service' => $service,
            'title' => $title,
            'message' => $message,
            'recommended_action' => $action,
            'status' => AdminAlert::STATUS_NEW,
            'source' => $source,
            'occurrences' => 1,
            'context' => $context,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->dispatch($alert);

        return $alert;
    }

    /** Marca como resueltas todas las alertas abiertas con este código. */
    public function resolveByCode(string $code): int
    {
        return AdminAlert::where('code', $code)
            ->whereIn('status', AdminAlert::OPEN_STATUSES)
            ->update(['status' => AdminAlert::STATUS_RESOLVED, 'resolved_at' => now()]);
    }

    public function acknowledge(AdminAlert $alert, User $admin): void
    {
        if ($alert->status === AdminAlert::STATUS_NEW) {
            $alert->update([
                'status' => AdminAlert::STATUS_ACKNOWLEDGED,
                'acknowledged_at' => now(),
                'acknowledged_by' => $admin->id,
            ]);
        }
    }

    public function resolve(AdminAlert $alert, ?User $admin = null): void
    {
        if ($alert->isOpen()) {
            $alert->update([
                'status' => AdminAlert::STATUS_RESOLVED,
                'resolved_at' => now(),
                'acknowledged_by' => $alert->acknowledged_by ?? $admin?->id,
            ]);
        }
    }

    /**
     * Puente desde Salud del sistema: registra las alertas activas y auto-
     * resuelve las de origen `health` cuya condición ya desapareció. Así el
     * detector existente NO se duplica: solo se le da persistencia e historial.
     *
     * @param  array<int,array<string,mixed>>  $healthAlerts  El bloque 'alerts' del resumen de salud.
     */
    public function syncFromHealth(array $healthAlerts): void
    {
        $activeCodes = [];

        foreach ($healthAlerts as $ha) {
            $code = 'health.' . ($ha['code'] ?? 'unknown');
            $activeCodes[] = $code;

            $this->record(
                code: $code,
                severity: $this->mapHealthSeverity((string) ($ha['severity'] ?? 'warning')),
                service: (string) ($ha['service'] ?? 'Sistema'),
                title: (string) ($ha['service'] ?? 'Sistema'),
                message: (string) ($ha['message'] ?? ''),
                action: self::HEALTH_ACTIONS[$ha['code'] ?? ''] ?? null,
                source: 'health',
                context: array_filter(['link' => $ha['link'] ?? null]),
            );
        }

        // Auto-resolución: alertas de salud abiertas que ya no están activas.
        AdminAlert::where('source', 'health')
            ->whereIn('status', AdminAlert::OPEN_STATUSES)
            ->whereNotIn('code', $activeCodes ?: ['__none_active__'])
            ->update(['status' => AdminAlert::STATUS_RESOLVED, 'resolved_at' => now()]);
    }

    /**
     * Detector de seguridad: ráfaga de logins fallidos. Lee el contador de la
     * ventana actual (lo alimenta AuthController) y registra/resuelve la alerta.
     */
    public function syncSecurity(): void
    {
        $threshold = (int) config('alerts.security.failed_login_threshold', 20);
        $failed = $this->failedLoginsInWindow();

        if ($failed >= $threshold) {
            $this->record(
                code: 'security.failed_login_burst',
                severity: 'high',
                service: 'Seguridad',
                title: 'Ráfaga de inicios de sesión fallidos',
                message: "{$failed} intentos de inicio de sesión fallidos en los últimos minutos.",
                action: self::HEALTH_ACTIONS['security.failed_login_burst'],
                source: 'security',
                context: ['failed_attempts' => $failed],
            );
        } else {
            $this->resolveByCode('security.failed_login_burst');
        }
    }

    /** Suma los intentos fallidos de la ventana actual y la anterior. */
    private function failedLoginsInWindow(): int
    {
        $windowMinutes = (int) config('alerts.security.failed_login_window_minutes', 10);
        try {
            $current = (int) Cache::get(self::FAILED_LOGIN_PREFIX . $this->windowKey(0, $windowMinutes), 0);
            $previous = (int) Cache::get(self::FAILED_LOGIN_PREFIX . $this->windowKey(1, $windowMinutes), 0);

            return $current + $previous;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Registra un intento de login fallido (lo llama AuthController). */
    public static function recordFailedLogin(): void
    {
        try {
            $windowMinutes = (int) config('alerts.security.failed_login_window_minutes', 10);
            $key = self::FAILED_LOGIN_PREFIX . self::currentWindowKey($windowMinutes);
            Cache::add($key, 0, now()->addMinutes($windowMinutes * 2));
            Cache::increment($key);
        } catch (\Throwable) {
            // La seguridad best-effort nunca debe romper el login.
        }
    }

    private static function currentWindowKey(int $windowMinutes): string
    {
        return (string) intdiv(now()->timestamp, max(1, $windowMinutes) * 60);
    }

    private function windowKey(int $agoBuckets, int $windowMinutes): string
    {
        return (string) (intdiv(now()->timestamp, max(1, $windowMinutes) * 60) - $agoBuckets);
    }

    /** Poda del historial: elimina alertas resueltas más antiguas que la retención. */
    public function prune(): int
    {
        $days = (int) config('alerts.retention.resolved_days', 90);

        return (int) AdminAlert::where('status', AdminAlert::STATUS_RESOLVED)
            ->where('resolved_at', '<', now()->subDays($days))
            ->delete();
    }

    /** Empuja a los canales externos configurados (best-effort, aislado). */
    private function dispatch(AdminAlert $alert): void
    {
        foreach ((array) config('alerts.channels', []) as $channelClass) {
            try {
                $channel = app($channelClass);
                if ($channel instanceof AlertChannel) {
                    $channel->deliver($alert);
                }
            } catch (\Throwable) {
                // Un canal caído no puede impedir el registro ni otros canales.
            }
        }
    }

    private function mapHealthSeverity(string $severity): string
    {
        return match ($severity) {
            'critical' => 'critical',
            'warning' => 'medium',
            default => 'low',
        };
    }

    private function severityRank(string $severity): int
    {
        return match ($severity) {
            'critical' => 4,
            'high' => 3,
            'medium' => 2,
            default => 1,
        };
    }
}
