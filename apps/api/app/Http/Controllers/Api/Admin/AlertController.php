<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAlert;
use App\Services\Alerts\AlertCenter;
use App\Services\Health\HealthCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Centro de alertas administrativas (persistente) — SOLO super_admin.
 * Historial, filtros, reconocimiento y resolución. La detección vive en
 * Salud del sistema y en los hooks de seguridad; aquí solo se administra.
 */
class AlertController extends Controller
{
    public function __construct(
        private readonly AlertCenter $center,
        private readonly HealthCheckService $health,
    ) {}

    private function assertSuperAdmin(Request $request): void
    {
        abort_unless(
            $request->user()?->hasRole('super_admin'),
            403,
            'Solo el super administrador puede administrar las alertas.'
        );
    }

    /**
     * Mantiene el centro fresco aunque no haya scheduler: sincroniza como
     * máximo una vez por minuto (guarda en cache) antes de listar.
     */
    private function syncThrottled(): void
    {
        try {
            $lock = Cache::add('alerts:sync:lock', 1, now()->addSeconds(60));
            if ($lock) {
                $this->center->syncFromHealth($this->health->summary()['alerts'] ?? []);
                $this->center->syncSecurity();
            }
        } catch (\Throwable) {
            // Sincronización best-effort; el listado sigue funcionando.
        }
    }

    /** GET /api/admin/alerts */
    public function index(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $this->syncThrottled();

        $filters = $request->validate([
            'status' => ['nullable', 'in:new,acknowledged,resolved,open'],
            'severity' => ['nullable', 'in:critical,high,medium,low'],
            'service' => ['nullable', 'string', 'max:40'],
        ]);

        $query = AdminAlert::query()
            ->with('acknowledger:id,name,username,avatar')
            // Orden: severidad desc y luego más reciente.
            ->orderByRaw("CASE severity WHEN 'critical' THEN 4 WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END DESC")
            ->orderByDesc('last_seen_at');

        if (($filters['status'] ?? null) === 'open') {
            $query->whereIn('status', AdminAlert::OPEN_STATUSES);
        } elseif ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }
        if ($severity = $filters['severity'] ?? null) {
            $query->where('severity', $severity);
        }
        if ($service = $filters['service'] ?? null) {
            $query->where('service', $service);
        }

        $page = $query->paginate(30)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (AdminAlert $a) => $this->present($a))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** GET /api/admin/alerts/summary — contadores para el badge del panel. */
    public function summary(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $this->syncThrottled();

        $open = AdminAlert::whereIn('status', AdminAlert::OPEN_STATUSES);

        return response()->json([
            'data' => [
                'open' => (clone $open)->count(),
                'new' => AdminAlert::where('status', AdminAlert::STATUS_NEW)->count(),
                'critical_open' => (clone $open)->where('severity', 'critical')->count(),
                'high_open' => (clone $open)->where('severity', 'high')->count(),
            ],
        ]);
    }

    /** POST /api/admin/alerts/{alert}/acknowledge */
    public function acknowledge(Request $request, AdminAlert $alert): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $this->center->acknowledge($alert, $request->user());

        return response()->json(['message' => 'Alerta reconocida.', 'data' => $this->present($alert->fresh())]);
    }

    /** POST /api/admin/alerts/{alert}/resolve */
    public function resolve(Request $request, AdminAlert $alert): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $this->center->resolve($alert, $request->user());

        return response()->json(['message' => 'Alerta resuelta.', 'data' => $this->present($alert->fresh())]);
    }

    private function present(AdminAlert $a): array
    {
        return [
            'id' => $a->id,
            'code' => $a->code,
            'severity' => $a->severity,
            'service' => $a->service,
            'title' => $a->title,
            'message' => $a->message,
            'recommended_action' => $a->recommended_action,
            'status' => $a->status,
            'source' => $a->source,
            'occurrences' => $a->occurrences,
            'context' => $a->context,
            'first_seen_at' => optional($a->first_seen_at)->toIso8601String(),
            'last_seen_at' => optional($a->last_seen_at)->toIso8601String(),
            'acknowledged_at' => optional($a->acknowledged_at)->toIso8601String(),
            'resolved_at' => optional($a->resolved_at)->toIso8601String(),
            'acknowledged_by' => $a->acknowledger ? [
                'id' => $a->acknowledger->id,
                'name' => $a->acknowledger->name,
            ] : null,
        ];
    }
}
