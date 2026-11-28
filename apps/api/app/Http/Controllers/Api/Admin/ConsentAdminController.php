<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ConsentRecord;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Legal\ConsentLedger;
use App\Services\Legal\LegalConsentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConsentAdminController extends Controller
{
    private const KIND_LABELS = [
        'terms' => 'Términos y Condiciones',
        'privacy' => 'Aviso de Privacidad',
        'age_declaration' => 'Declaración de edad',
        'cookies' => 'Cookies',
        'recurring_charge' => 'Cobro automático de suscripción',
        'biometric_identity' => 'Datos biométricos (verificación de identidad)',
    ];

    private const ACTION_LABELS = [
        'accepted' => 'Aceptó',
        'acknowledged' => 'Leyó y reconoció',
        'rejected' => 'Rechazó las opcionales',
        'updated' => 'Cambió sus preferencias',
        'withdrawn' => 'Retiró su consentimiento',
    ];

    private const METHOD_LABELS = [
        'checkbox' => 'Casilla marcada por la persona',
        'accept_all_button' => 'Botón «Aceptar todas»',
        'reject_optional_button' => 'Botón «Rechazar opcionales»',
        'save_preferences_button' => 'Botón «Guardar preferencias»',
    ];

    private const SOURCE_LABELS = [
        'web.register' => 'Web · formulario de registro',
        'mobile.register' => 'App · formulario de registro',
        'api.register' => 'Registro por API (sin pantalla identificada)',
        'web.legal_dialog' => 'Web · aviso de documentos nuevos',
        'mobile.legal_dialog' => 'App · aviso de documentos nuevos',
        'web.cookie_banner' => 'Web · aviso de cookies',
        'web.cookie_settings' => 'Web · preferencias de cookies',
        'web.subscribe_confirm' => 'Web · confirmación de suscripción',
        'mobile.subscribe_confirm' => 'App · confirmación de suscripción',
        'web.identity_verification' => 'Web · verificación de identidad',
    ];

    public function __construct(
        private readonly ConsentLedger $ledger,
        private readonly LegalConsentService $consents,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'user' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'kind' => ['nullable', Rule::in(ConsentRecord::KINDS)],
            'action' => ['nullable', Rule::in(ConsentRecord::ACTIONS)],
            'version' => ['nullable', 'string', 'max:32'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = ConsentRecord::query()->with(['evidence', 'user:id,name,email,username', 'document:id,published_at,title']);
        $timezone = (string) config('legal.timezone', 'America/Mexico_City');

        if ($term = trim((string) ($filters['user'] ?? ''))) {
            if (ctype_digit($term)) {
                $query->where('user_id', (int) $term);
            } else {
                $like = '%'.mb_strtolower($term).'%';
                $ids = User::query()
                    ->whereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(username) LIKE ?', [$like])
                    ->limit(200)
                    ->pluck('id');
                $hmacs = str_contains($term, '@') ? $this->ledger->emailHmacs($term) : [];
                $query->where(function ($inner) use ($ids, $hmacs) {
                    $inner->whereIn('user_id', $ids);
                    if ($hmacs !== []) {
                        $inner->orWhereHas('evidence', fn ($evidence) => $evidence->whereIn('email_hmac', $hmacs));
                    }
                });
            }
        }
        if (! empty($filters['from'])) {
            $query->where('occurred_at', '>=', CarbonImmutable::parse($filters['from'], $timezone)->startOfDay()->utc()->format('Y-m-d H:i:s.uP'));
        }
        if (! empty($filters['to'])) {
            $query->where('occurred_at', '<=', CarbonImmutable::parse($filters['to'], $timezone)->endOfDay()->utc()->format('Y-m-d H:i:s.uP'));
        }
        foreach (['kind', 'action'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['version'])) {
            $query->where('document_version', $filters['version']);
        }

        $page = $query->orderByDesc('id')->paginate(25);

        AuditLogger::log(
            $request,
            'consent.history_view',
            'consent',
            null,
            null,
            'Consulta del historial de consentimientos'.$this->filtersSummary($filters),
        );

        return response()->json([
            'data' => collect($page->items())->map(fn (ConsentRecord $record) => $this->present($record))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
            'filters' => [
                'kinds' => collect(self::KIND_LABELS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
                'actions' => collect(self::ACTION_LABELS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
                'versions' => LegalDocument::query()->orderByDesc('published_at')->get(['type', 'version', 'published_at'])
                    ->map(fn ($document) => [
                        'type' => $document->type,
                        'version' => $document->version,
                        'published_at' => $document->published_at?->toIso8601String(),
                    ])->values(),
            ],
            'timezone' => $timezone,
        ]);
    }

    public function show(Request $request, ConsentRecord $record): JsonResponse
    {
        $record->load(['evidence', 'user:id,name,email,username', 'document:id,published_at,title']);
        $previous = ConsentRecord::query()->where('id', '<', $record->id)->orderByDesc('id')->value('record_hash');

        AuditLogger::log($request, 'consent.record_view', 'consent', $record->id, $record->uuid, 'Consulta de la evidencia de un consentimiento');

        return response()->json([
            'data' => $this->present($record) + [
                'verification' => $this->ledger->verifyRecord($record, $previous ?? ConsentLedger::GENESIS_HASH),
            ],
        ]);
    }

    public function user(Request $request, int $userId): JsonResponse
    {
        $user = User::query()->find($userId, ['id', 'name', 'email', 'username', 'created_at']);
        $records = ConsentRecord::query()
            ->with(['evidence', 'user:id,name,email,username', 'document:id,published_at,title'])
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        abort_if(! $user && $records->isEmpty(), 404, 'No hay registros para esta cuenta.');

        AuditLogger::log($request, 'consent.user_view', 'user', $userId, 'Usuario #'.$userId, 'Consulta del historial de consentimientos de una cuenta');

        return response()->json([
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'username' => $user->username,
                'created_at' => $user->created_at?->toIso8601String(),
                'exists' => true,
            ] : ['id' => $userId, 'exists' => false],
            'status' => $user ? $this->consents->status($user) : null,
            'records' => $records->map(fn (ConsentRecord $record) => $this->present($record))->values(),
            'timezone' => (string) config('legal.timezone', 'America/Mexico_City'),
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $result = $this->ledger->verifyChain();

        AuditLogger::log(
            $request,
            'consent.verify',
            'consent',
            null,
            null,
            $result['valid']
                ? "Verificación de integridad correcta ({$result['checked']} registros)"
                : 'Verificación de integridad con problemas: '.($result['first_problem']['reason'] ?? 'desconocido'),
        );

        return response()->json(['data' => $result]);
    }

    private function present(ConsentRecord $record): array
    {
        $timezone = (string) config('legal.timezone', 'America/Mexico_City');
        $occurred = CarbonImmutable::parse((string) $record->getRawOriginal('occurred_at'))->utc();
        $user = $record->user;
        $evidence = $record->evidence;
        $choices = $record->choices;

        return [
            'id' => (int) $record->id,
            'reference' => $record->uuid,
            'user' => $record->user_id === null ? null : [
                'id' => (int) $record->user_id,
                'name' => $user?->name,
                'email' => $user?->email,
                'username' => $user?->username,
                'exists' => $user !== null,
            ],
            'kind' => $record->kind,
            'kind_label' => self::KIND_LABELS[$record->kind] ?? $record->kind,
            'action' => $record->action,
            'action_label' => self::ACTION_LABELS[$record->action] ?? $record->action,
            'document' => $record->document_version === null ? null : [
                'version' => $record->document_version,
                'sha256' => $record->document_sha256,
                'title' => $record->document?->title,
                'published_at' => $record->document?->published_at?->toIso8601String(),
            ],
            'choices' => $choices,
            'choices_label' => $this->choicesLabel($record->kind, $choices),
            'method' => $record->method,
            'method_label' => self::METHOD_LABELS[$record->method] ?? $record->method,
            'source' => $record->source,
            'source_label' => self::SOURCE_LABELS[$record->source] ?? $record->source,
            'occurred_at_utc' => $occurred->format('Y-m-d\TH:i:s.u\Z'),
            'occurred_at_local' => $occurred->setTimezone($timezone)->format('d/m/Y H:i:s'),
            'evidence' => $evidence ? [
                'ip_address' => $evidence->ip_address,
                'user_agent' => $evidence->user_agent,
                'email_matches_current' => $user && $evidence->email_hmac
                    ? collect($this->ledger->emailHmacs($user->email))->contains(fn (string $hmac) => hash_equals($hmac, (string) $evidence->email_hmac))
                    : null,
            ] : null,
            'evidence_pruned' => $evidence === null,
            'record_hash' => $record->record_hash,
            'prev_hash' => $record->prev_hash,
            'evidence_sha256' => $record->evidence_sha256,
        ];
    }

    private function choicesLabel(string $kind, ?array $choices): ?string
    {
        if (! $choices) {
            return null;
        }

        return match ($kind) {
            'cookies' => 'Necesarias: siempre activas · Medición: '.(! empty($choices['analytics']) ? 'aceptada' : 'rechazada'),
            'recurring_charge' => sprintf(
                '%s · US$%s al mes',
                ($choices['plan'] ?? '') === 'premium_plus' ? 'Premium Plus' : 'Premium',
                number_format((float) ($choices['price_usd'] ?? 0), 2),
            ),
            'age_declaration' => 'Declaró tener al menos 13 años y, si es menor de edad, permiso de su madre, padre o tutor',
            'biometric_identity' => sprintf(
                'Documento: %s · Servicio: %s',
                ($choices['document_type'] ?? '') === 'passport' ? 'pasaporte' : 'identificación oficial',
                $choices['provider'] ?? '—',
            ),
            default => null,
        };
    }

    private function filtersSummary(array $filters): string
    {
        $parts = [];
        foreach (['user' => 'usuario', 'from' => 'desde', 'to' => 'hasta', 'kind' => 'tipo', 'action' => 'estado', 'version' => 'versión'] as $key => $label) {
            if (empty($filters[$key])) {
                continue;
            }
            $value = (string) $filters[$key];
            if ($key === 'user') {
                $value = ctype_digit($value) ? '#'.$value : 'búsqueda por texto';
            }
            $parts[] = $label.': '.mb_substr($value, 0, 60);
        }

        return $parts === [] ? '' : ' ('.implode(', ', $parts).')';
    }
}
