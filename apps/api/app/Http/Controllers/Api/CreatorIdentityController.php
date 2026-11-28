<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CreatorIdentityVerification;
use App\Services\IdentityVerificationService;
use App\Services\Legal\LegalConsentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreatorIdentityController extends Controller
{
    public function __construct(private readonly IdentityVerificationService $identity) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->identity->status($request->user()));
    }

    public function start(Request $request, LegalConsentService $consents): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->identity->canSubmit($user), 403, 'Solo los creadores pueden verificar su identidad.');

        $data = $request->validate([
            'document_type' => ['required', 'string', 'in:id_card,passport'],
            'consent' => ['accepted'],
        ], [
            'document_type.in' => 'Elige identificación oficial o pasaporte.',
            'consent.accepted' => 'Acepta que el servicio de verificación revise tu identificación y tu selfie.',
        ]);

        $url = $this->identity->start($user, $data['document_type']);

        $provider = CreatorIdentityVerification::where('user_id', $user->id)
            ->where('status', CreatorIdentityVerification::STATUS_PENDING)
            ->latest('id')
            ->value('provider');
        $consents->recordBiometricConsent($user, $data['document_type'], (string) ($provider ?? 'desconocido'), $request);

        return response()->json([
            'url' => $url,
            'identity' => $this->identity->status($user, false),
        ], 201);
    }
}
