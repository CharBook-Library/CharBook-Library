<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Legal\LegalConsentService;
use App\Services\Legal\LegalDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LegalController extends Controller
{
    public function __construct(
        private readonly LegalDocuments $documents,
        private readonly LegalConsentService $consents,
    ) {}

    public function show(string $type): JsonResponse
    {
        abort_unless($this->documents->isType($type), 404);

        $document = $this->documents->current($type);
        abort_unless($document !== null, 503, 'El documento no está disponible en este momento.');

        return response()
            ->json(['data' => $this->documents->present($document)])
            ->header('Cache-Control', 'public, max-age=300');
    }

    public function versions(string $type): JsonResponse
    {
        abort_unless($this->documents->isType($type), 404);

        return response()->json([
            'data' => $this->documents->versions($type)->map(fn ($document) => [
                'version' => $document->version,
                'title' => $document->title,
                'summary' => $document->summary,
                'sha256' => $document->content_sha256,
                'requires_acceptance' => (bool) $document->requires_acceptance,
                'published_at' => $document->published_at?->toIso8601String(),
            ])->values(),
        ])->header('Cache-Control', 'public, max-age=300');
    }

    public function version(string $type, string $version): JsonResponse
    {
        abort_unless($this->documents->isType($type), 404);

        $document = $this->documents->find($type, $version);
        abort_unless($document !== null, 404);

        return response()
            ->json(['data' => $this->documents->present($document)])
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function cookies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'consent_id' => ['required', 'uuid'],
            'analytics' => ['required', 'boolean'],
            'method' => ['required', Rule::in(LegalConsentService::COOKIE_METHODS)],
            'source' => ['nullable', Rule::in(['web.cookie_banner', 'web.cookie_settings'])],
        ]);

        $record = $this->consents->recordCookieChoice(
            $request->user('sanctum'),
            strtolower($data['consent_id']),
            (bool) $data['analytics'],
            $data['method'],
            $data['source'] ?? 'web.cookie_banner',
            $request,
        );

        return response()->json([
            'data' => [
                'reference' => $record->uuid,
                'action' => $record->action,
                'version' => $record->document_version,
                'analytics' => (bool) data_get($record->choices, 'analytics', false),
                'recorded_at' => $record->occurred_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->consents->status($request->user())]);
    }

    public function accept(Request $request): JsonResponse
    {
        $user = $request->user();
        $required = (array) config('legal.required_for_account', []);

        $data = $request->validate([
            'documents' => ['required', 'array', 'min:1'],
            'documents.*' => ['string', Rule::in([...$required, 'age'])],
            'accept_terms' => ['nullable', 'boolean'],
            'acknowledge_privacy' => ['nullable', 'boolean'],
            'confirm_age' => ['nullable', 'boolean'],
            'source' => ['nullable', 'string', 'max:60'],
        ]);

        $documents = array_values(array_unique($data['documents']));
        $errors = [];
        if (in_array('terms', $documents, true) && ! ($data['accept_terms'] ?? false)) {
            $errors['accept_terms'] = ['Marca la casilla para aceptar los Términos y Condiciones.'];
        }
        if (in_array('privacy', $documents, true) && ! ($data['acknowledge_privacy'] ?? false)) {
            $errors['acknowledge_privacy'] = ['Marca la casilla para confirmar que leíste el Aviso de Privacidad.'];
        }
        if (in_array('age', $documents, true) && ! ($data['confirm_age'] ?? false)) {
            $errors['confirm_age'] = ['Marca la casilla para confirmar tu edad.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $source = $this->consents->normalizeSource($data['source'] ?? null, 'web.legal_dialog');
        if (! in_array($source, ['web.legal_dialog', 'mobile.legal_dialog'], true)) {
            $source = 'web.legal_dialog';
        }

        $this->consents->acceptForUser($user, $documents, $request, $source, in_array('age', $documents, true));

        return response()->json([
            'message' => 'Gracias. Guardamos tu aceptación.',
            'data' => $this->consents->status($user),
        ]);
    }
}
