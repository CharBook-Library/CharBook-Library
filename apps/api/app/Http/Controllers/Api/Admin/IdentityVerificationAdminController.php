<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreatorIdentityVerification;
use App\Services\IdentityVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IdentityVerificationAdminController extends Controller
{
    public function __construct(private readonly IdentityVerificationService $identity) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected,expired'],
        ]);

        $page = CreatorIdentityVerification::with('user:id,name,username,email')
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate(30);

        return response()->json(
            $page->through(fn (CreatorIdentityVerification $verification) => $this->present($verification))->toArray()
            + ['providers' => $this->identity->providerSummary()]
        );
    }

    private function present(CreatorIdentityVerification $verification): array
    {
        $user = $verification->user;

        return [
            'id' => $verification->id,
            'status' => $verification->status,
            'provider' => $verification->provider,
            'provider_status' => $verification->provider_status,
            'document_type' => $verification->document_type,
            'document_country' => $verification->document_country,
            'over_18' => $verification->over_18,
            'legal_name' => $verification->legal_name,
            'document_last4' => $verification->document_last4,
            'document_expires_on' => $verification->document_expires_on?->toDateString(),
            'rejection_reason' => $verification->rejection_reason,
            'submitted_at' => $verification->created_at?->toIso8601String(),
            'decided_at' => $verification->reviewed_at?->toIso8601String(),
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
            ] : null,
        ];
    }
}
