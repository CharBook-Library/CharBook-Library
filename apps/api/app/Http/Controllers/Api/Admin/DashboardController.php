<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Health\HealthCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard ejecutivo — centro de control de CharBook.
 *
 * Filosofía: cada bloque responde a una PREGUNTA de negocio u operación
 * (¿hay algo que atender ahora?, ¿cómo crece la base?, ¿está sano el sistema?),
 * nunca métricas decorativas.
 *
 * Rendimiento: todo el resumen se cachea unos segundos (config
 * dashboard.summary_cache_seconds) para soportar varios admins con
 * auto-refresh sin recalcular por petición. Cada bloque está aislado en
 * try/catch: si una tabla opcional falta o una consulta falla, el resto del
 * dashboard sigue respondiendo (misma filosofía que Salud del sistema).
 *
 * Seguridad: solo expone conteos y etiquetas de estado, jamás datos
 * personales de usuarios individuales ni mensajes de error crudos.
 */
class DashboardController extends Controller
{
    /** Clave del resumen cacheado (se invalida al resolver trabajo pendiente). */
    public const CACHE_KEY = 'admin:dashboard:summary';

    /**
     * Invalida el resumen cacheado. Se llama desde las acciones del staff que
     * vacían la cola de trabajo (resolver un reporte, moderar una obra, resolver
     * una solicitud de creador) para que el dashboard NO siga mostrando
     * "pendientes" que ya se atendieron hasta que expire el TTL.
     */
    public static function forgetSummary(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function __construct(private readonly HealthCheckService $health) {}

    /** GET /api/admin/dashboard */
    public function summary(Request $request): JsonResponse
    {
        $ttl = (int) config('dashboard.summary_cache_seconds', 60);

        $data = Cache::remember(self::CACHE_KEY, $ttl, fn () => [
            'system' => $this->system(),
            'users' => $this->users(),
            'content' => $this->content(),
            'moderation' => $this->moderation(),
            'monetization' => $this->monetization(),
            'engagement' => $this->engagement(),
            'trends' => $this->trends(),
            'recent_admin_actions' => $this->recentAdminActions(),
            'generated_at' => now()->toIso8601String(),
        ]);

        return response()->json(['data' => $data], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Estado del sistema — reutiliza Salud del sistema (ya cacheado). Solo
     * etiquetas de estado y conteos de alertas; nunca internals sensibles.
     */
    private function system(): array
    {
        try {
            $s = $this->health->summary();
            $alerts = $s['alerts'] ?? [];

            return [
                'status' => $s['overall']['status'] ?? 'ok',
                'components' => $s['overall']['components'] ?? [],
                'active_alerts' => count(array_filter($alerts, fn ($a) => ! ($a['acked'] ?? false))),
                'critical_alerts' => count(array_filter(
                    $alerts,
                    fn ($a) => ($a['severity'] ?? null) === 'critical' && ! ($a['acked'] ?? false)
                )),
            ];
        } catch (\Throwable) {
            return ['status' => 'unknown', 'components' => [], 'active_alerts' => 0, 'critical_alerts' => 0];
        }
    }

    /** Usuarios: base y crecimiento (¿cómo crece la comunidad?). */
    private function users(): array
    {
        try {
            $onlineWindow = (int) config('health.presence.online_window_minutes', 3);

            return [
                'total' => (int) DB::table('users')->count(),
                'online_now' => (int) DB::table('users')
                    ->where('last_seen_at', '>=', now()->subMinutes($onlineWindow))->count(),
                'new_today' => (int) DB::table('users')->where('created_at', '>=', now()->startOfDay())->count(),
                'new_7d' => (int) DB::table('users')->where('created_at', '>=', now()->subDays(7))->count(),
                'new_30d' => (int) DB::table('users')->where('created_at', '>=', now()->subDays(30))->count(),
                'suspended' => $this->countSuspended(),
            ];
        } catch (\Throwable) {
            return ['total' => 0, 'online_now' => 0, 'new_today' => 0, 'new_7d' => 0, 'new_30d' => 0, 'suspended' => 0];
        }
    }

    /** Cuentas suspendidas/baneadas (solo si la migración account_status se aplicó). */
    private function countSuspended(): int
    {
        try {
            if (! Schema::hasColumn('users', 'account_status')) {
                return 0;
            }

            return (int) DB::table('users')->whereIn('account_status', ['suspended', 'banned'])->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Contenido: catálogo y lo que espera revisión (accionable). */
    private function content(): array
    {
        try {
            $books = DB::table('books');

            return [
                'books_total' => (int) (clone $books)->count(),
                'books_published' => (int) (clone $books)->where('is_published', true)->count(),
                'books_pending_review' => (int) (clone $books)->where('submission_status', 'review')->count(),
                'authors_total' => (int) DB::table('authors')->count(),
                'categories_total' => (int) DB::table('categories')->count(),
            ];
        } catch (\Throwable) {
            return ['books_total' => 0, 'books_published' => 0, 'books_pending_review' => 0, 'authors_total' => 0, 'categories_total' => 0];
        }
    }

    /** Moderación: la cola de trabajo del staff (todo accionable). */
    private function moderation(): array
    {
        return [
            'reports_open' => $this->safeCount(fn () => DB::table('reports')
                ->whereIn('status', ['open', 'in_review'])->count()),
            'creator_applications_pending' => $this->safeCount(fn () => DB::table('creator_applications')
                ->whereIn('status', ['pending', 'changes_requested'])->count()),
            'works_pending_review' => $this->safeCount(fn () => DB::table('books')
                ->where('submission_status', 'review')->count()),
        ];
    }

    /** Monetización: ingresos y lo que puede fallar en pagos (accionable). */
    private function monetization(): array
    {
        return [
            'active_subscriptions' => $this->safeCount(fn () => DB::table('subscriptions')
                ->where('status', 'active')->count()),
            'past_due_subscriptions' => $this->safeCount(fn () => DB::table('subscriptions')
                ->where('status', 'past_due')->count()),
            'revenue_today_usd' => $this->safeSum(fn () => DB::table('revenue_events')
                ->where('created_at', '>=', now()->startOfDay())->sum('platform_usd')),
            'revenue_30d_usd' => $this->safeSum(fn () => DB::table('revenue_events')
                ->where('created_at', '>=', now()->subDays(30))->sum('platform_usd')),
            'payouts_pending' => $this->safeCount(fn () => DB::table('payouts')
                ->whereIn('status', ['requested', 'processing'])->count()),
            'payouts_failed' => $this->safeCount(fn () => DB::table('payouts')
                ->where('status', 'failed')->count()),
        ];
    }

    /** Engagement: uso real de la biblioteca. */
    private function engagement(): array
    {
        return [
            'views_total' => $this->safeSum(fn () => DB::table('books')->sum('views_count')),
            'downloads_total' => $this->safeSum(fn () => DB::table('books')->sum('downloads_count')),
            'reads_valid_7d' => $this->safeCount(fn () => DB::table('reading_events')
                ->where('is_valid', true)->where('day', '>=', now()->subDays(7)->toDateString())->count()),
        ];
    }

    /** Tendencias de 14 días: crecimiento de usuarios e ingresos por día. */
    private function trends(): array
    {
        return [
            'new_users_by_day' => $this->seriesByDay('users', 'created_at'),
            'revenue_by_day' => $this->revenueByDay(),
        ];
    }

    private function seriesByDay(string $table, string $column, int $days = 14): array
    {
        try {
            $from = now()->subDays($days - 1)->startOfDay();
            $raw = DB::table($table)
                ->selectRaw('DATE(' . $column . ') as d, COUNT(*) as c')
                ->where($column, '>=', $from)
                ->groupBy('d')->pluck('c', 'd');
        } catch (\Throwable) {
            $raw = collect();
        }

        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = now()->subDays($i)->format('Y-m-d');
            $out[] = ['date' => $day, 'count' => (int) ($raw[$day] ?? 0)];
        }

        return $out;
    }

    private function revenueByDay(int $days = 14): array
    {
        try {
            $from = now()->subDays($days - 1)->startOfDay();
            $raw = DB::table('revenue_events')
                ->selectRaw('DATE(created_at) as d, SUM(platform_usd) as s')
                ->where('created_at', '>=', $from)
                ->groupBy('d')->pluck('s', 'd');
        } catch (\Throwable) {
            $raw = collect();
        }

        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = now()->subDays($i)->format('Y-m-d');
            $out[] = ['date' => $day, 'amount' => round((float) ($raw[$day] ?? 0), 2)];
        }

        return $out;
    }

    /** Acciones administrativas recientes (transparencia operativa). */
    private function recentAdminActions(): array
    {
        try {
            return DB::table('admin_audit_logs as l')
                ->leftJoin('users as u', 'u.id', '=', 'l.admin_id')
                ->orderByDesc('l.created_at')
                ->limit(8)
                ->get(['l.action', 'l.entity_type', 'l.entity_label', 'l.created_at', 'u.name as admin_name'])
                ->map(fn ($r) => [
                    'action' => $r->action,
                    'entity_type' => $r->entity_type,
                    'entity_label' => $r->entity_label,
                    'admin_name' => $r->admin_name,
                    'created_at' => $r->created_at,
                ])->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Conteo tolerante: tabla ausente o consulta fallida → 0, sin romper. */
    private function safeCount(\Closure $fn): int
    {
        try {
            return (int) $fn();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Suma tolerante (para dinero/contadores acumulados). */
    private function safeSum(\Closure $fn): float
    {
        try {
            return round((float) $fn(), 2);
        } catch (\Throwable) {
            return 0.0;
        }
    }
}
