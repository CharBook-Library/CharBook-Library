<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Registro de auditoría administrativa — SOLO super_admin.
 * Los logs se escriben vía App\Services\AuditLogger; aquí se leen y se
 * mantienen (borrado selectivo, purga por antigüedad o vaciado total).
 * Todo borrado queda RE-AUDITADO después de ejecutarse, así el registro
 * nunca pierde el rastro de quién lo limpió.
 */
class AuditLogController extends Controller
{
    /** Tope de filas por exportación síncrona (evita agotar memoria). */
    private const EXPORT_MAX = 10000;

    private function assertSuperAdmin(Request $request): void
    {
        abort_unless(
            $request->user()?->hasRole('super_admin'),
            403,
            'Solo el super administrador puede administrar la auditoría.'
        );
    }
    public function index(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $filters = $this->validateFilters($request);
        $query = $this->filteredQuery($filters);
        $page = $query->paginate(30)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn ($l) => $this->presentRow($l))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** Valida el set completo de filtros de consulta (compartido por index y export). */
    private function validateFilters(Request $request): array
    {
        return $request->validate([
            'action' => ['nullable', 'string', 'max:80'],
            'admin_id' => ['nullable', 'integer', 'min:1'],
            'admin_email' => ['nullable', 'string', 'max:200'],
            'entity_type' => ['nullable', 'string', 'max:40'],
            'entity_id' => ['nullable', 'integer', 'min:1'],
            'ip' => ['nullable', 'string', 'max:45'],
            'search' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['nullable', 'in:asc,desc'],
        ]);
    }

    /** Construye la query filtrada. Los LIKE usan ESCAPE para neutralizar %/_ del usuario. */
    private function filteredQuery(array $filters): \Illuminate\Database\Query\Builder
    {
        $sort = ($filters['sort'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $query = DB::table('admin_audit_logs as l')
            ->leftJoin('users as u', 'u.id', '=', 'l.admin_id')
            ->orderBy('l.created_at', $sort)
            ->select([
                'l.id', 'l.action', 'l.entity_type', 'l.entity_id', 'l.entity_label',
                'l.reason', 'l.changes', 'l.ip', 'l.created_at',
                'u.id as admin_user_id', 'u.name as admin_name',
                'u.username as admin_username', 'u.avatar as admin_avatar', 'u.email as admin_email',
            ]);

        if ($action = trim((string) ($filters['action'] ?? ''))) {
            $query->whereRaw("LOWER(l.action) LIKE ? ESCAPE '!'", [$this->likePattern($action) . '%']);
        }
        if (isset($filters['admin_id'])) {
            $query->where('l.admin_id', $filters['admin_id']);
        }
        if ($email = trim((string) ($filters['admin_email'] ?? ''))) {
            $query->whereRaw("LOWER(u.email) LIKE ? ESCAPE '!'", ['%' . $this->likePattern($email) . '%']);
        }
        if ($entityType = $filters['entity_type'] ?? null) {
            $query->where('l.entity_type', $entityType);
        }
        if (isset($filters['entity_id'])) {
            $query->where('l.entity_id', $filters['entity_id']);
        }
        if ($ip = trim((string) ($filters['ip'] ?? ''))) {
            $query->whereRaw("l.ip LIKE ? ESCAPE '!'", ['%' . $this->likePattern($ip) . '%']);
        }
        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $like = '%' . $this->likePattern($search) . '%';
            $query->where(fn ($q) => $q
                ->whereRaw("LOWER(l.entity_label) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(l.reason) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(l.action) LIKE ? ESCAPE '!'", [$like]));
        }
        if ($from = $filters['from'] ?? null) {
            $query->where('l.created_at', '>=', $from . ' 00:00:00');
        }
        if ($to = $filters['to'] ?? null) {
            $query->where('l.created_at', '<=', $to . ' 23:59:59');
        }

        return $query;
    }

    private function presentRow(object $l): array
    {
        return [
            'id' => $l->id,
            'action' => $l->action,
            'entity_type' => $l->entity_type,
            'entity_id' => $l->entity_id,
            'entity_label' => $l->entity_label,
            'reason' => $l->reason,
            'changes' => $l->changes ? json_decode($l->changes, true) : null,
            'ip' => $l->ip,
            'created_at' => $l->created_at,
            'admin' => $l->admin_user_id ? [
                'id' => $l->admin_user_id,
                'name' => $l->admin_name,
                'username' => $l->admin_username,
                'avatar' => $l->admin_avatar,
            ] : null,
        ];
    }

    /** Lista de acciones distintas (para el filtro del frontend). */
    public function actions(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasRole('super_admin'), 403);

        return response()->json([
            'data' => DB::table('admin_audit_logs')
                ->select('action')->distinct()->orderBy('action')
                ->pluck('action'),
        ]);
    }

    // ─────────────────────────── Exportación ───────────────────────────

    /**
     * GET /api/admin/audit-logs/export?format=csv|json — exporta el resultado
     * FILTRADO (mismos filtros que index). Acotado a EXPORT_MAX filas para no
     * agotar memoria; el frontend puede afinar filtros/fechas si necesita más.
     * Pensado para "exportar antes de purgar" (cumplimiento/retención).
     */
    public function export(Request $request)
    {
        $this->assertSuperAdmin($request);

        $filters = $this->validateFilters($request);
        $format = $request->validate([
            'format' => ['nullable', 'in:csv,json'],
        ])['format'] ?? 'csv';

        $rows = $this->filteredQuery($filters)->limit(self::EXPORT_MAX)->get();

        AuditLogger::log(
            $request,
            'audit.export',
            entityType: 'audit_log',
            reason: "Exportación de auditoría ({$format}): " . $rows->count() . ' fila(s)',
        );

        $stamp = now()->format('Ymd_His');

        if ($format === 'json') {
            $payload = $rows->map(fn ($l) => $this->presentRow($l))->values();

            return response()->json([
                'generated_at' => now()->toIso8601String(),
                'count' => $rows->count(),
                'capped_at' => self::EXPORT_MAX,
                'data' => $payload,
            ], 200, [
                'Content-Disposition' => "attachment; filename=\"auditoria_{$stamp}.json\"",
            ], JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            // BOM para que Excel abra el CSV como UTF-8.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['id', 'fecha', 'admin', 'admin_email', 'accion', 'entidad', 'entidad_id', 'etiqueta', 'ip', 'motivo']);
            foreach ($rows as $l) {
                $cells = [
                    $l->id,
                    $l->created_at,
                    $l->admin_name ?? '(sistema/eliminado)',
                    $l->admin_email ?? '',
                    $l->action,
                    $l->entity_type ?? '',
                    $l->entity_id ?? '',
                    $l->entity_label ?? '',
                    $l->ip ?? '',
                    $l->reason ?? '',
                ];
                fputcsv($out, array_map($this->neutralizeCsvFormula(...), $cells));
            }
            fclose($out);
        }, "auditoria_{$stamp}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function neutralizeCsvFormula(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        return preg_match('/^ *(?:[=+\-@]|\t|\r)/', $value) === 1
            ? "'{$value}"
            : $value;
    }

    // ─────────────────────────── Mantenimiento ───────────────────────────

    /** DELETE /api/admin/audit-logs — elimina entradas seleccionadas por id. */
    public function destroySelected(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $deleted = DB::table('admin_audit_logs')
            ->whereIn('id', $data['ids'])
            ->where(fn ($query) => $query
                ->where('action', 'not like', 'consent.%')
                ->orWhere('created_at', '<', now()->subDays((int) config('legal.retention.consent_audit_days', 1825))))
            ->delete();

        AuditLogger::log(
            $request,
            'audit.delete_selected',
            entityType: 'audit_log',
            reason: trim(($data['reason'] ?? '') . " ({$deleted} entrada(s) eliminadas manualmente)"),
        );

        return response()->json([
            'message' => "{$deleted} entrada(s) de auditoría eliminadas.",
            'deleted' => $deleted,
        ]);
    }

    /**
     * DELETE /api/admin/audit-logs/older-than/{days} — purga por antigüedad.
     * La opción de retención: limpia lo viejo sin perder lo reciente.
     */
    public function purgeOlderThan(Request $request, int $days): JsonResponse
    {
        $this->assertSuperAdmin($request);

        abort_unless($days >= 7 && $days <= 365, 422, 'La antigüedad debe estar entre 7 y 365 días.');

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $cutoff = now()->subDays($days);
        $deleted = DB::table('admin_audit_logs')
            ->where('created_at', '<', $cutoff)
            ->where(fn ($query) => $query
                ->where('action', 'not like', 'consent.%')
                ->orWhere('created_at', '<', now()->subDays((int) config('legal.retention.consent_audit_days', 1825))))
            ->delete();

        AuditLogger::log(
            $request,
            'audit.purge_old',
            entityType: 'audit_log',
            reason: trim(($data['reason'] ?? '') . " (purga: {$deleted} entrada(s) anteriores a {$days} días)"),
        );

        return response()->json([
            'message' => $deleted > 0
                ? "{$deleted} entrada(s) con más de {$days} días eliminadas."
                : "No había entradas con más de {$days} días.",
            'deleted' => $deleted,
        ]);
    }

    /**
     * DELETE /api/admin/audit-logs/all — vacía el registro completo.
     *
     * La acción más destructiva del panel. Exige, además del rol super_admin:
     *  - confirmación escrita exacta (ELIMINAR_AUDITORIA);
     *  - motivo obligatorio (queda en el registro de la propia purga);
     *  - reautenticación con la contraseña actual (si la cuenta tiene una;
     *    las cuentas solo-Google ya pasaron 2FA en el login y aportan el
     *    motivo + confirmación escrita como segundo factor de intención).
     * El evento audit.delete_all se escribe DESPUÉS del borrado, así el rastro
     * mínimo de quién vació y por qué nunca se pierde.
     */
    public function destroyAll(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $user = $request->user();
        $rules = [
            'confirm' => ['required', 'in:ELIMINAR_AUDITORIA'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
        // Reautenticación: solo exigible si la cuenta tiene contraseña.
        if ($user->password) {
            $rules['password'] = ['required', 'current_password'];
        }
        $data = $request->validate($rules);

        $deleted = DB::table('admin_audit_logs')
            ->where(fn ($query) => $query
                ->where('action', 'not like', 'consent.%')
                ->orWhere('created_at', '<', now()->subDays((int) config('legal.retention.consent_audit_days', 1825))))
            ->delete();

        AuditLogger::log(
            $request,
            'audit.delete_all',
            entityType: 'audit_log',
            reason: trim($data['reason']) . " — registro vaciado por completo ({$deleted} entradas)",
        );

        return response()->json([
            'message' => "Registro de auditoría vaciado ({$deleted} entradas). Las consultas al historial de consentimientos se conservan.",
            'deleted' => $deleted,
        ]);
    }

    private function likePattern(string $value): string
    {
        return str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            mb_strtolower($value)
        );
    }
}
