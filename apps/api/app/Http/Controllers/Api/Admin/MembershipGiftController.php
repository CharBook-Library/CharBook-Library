<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ManualEntitlement;
use App\Models\User;
use App\Services\ManualEntitlementService;
use App\Services\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MembershipGiftController extends Controller
{
    public function __construct(
        private readonly ManualEntitlementService $gifts,
        private readonly UnlockService $unlocks,
    ) {}

    public function index(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403, 'Solo un super administrador puede ver los regalos de membresía.');

        return response()->json([
            'data' => $this->gifts->history($user),
            'meta' => [
                'plan' => $this->unlocks->activePlan($user) ?? 'free',
                'paid_plan' => $this->unlocks->paidPlan($user) ?? 'free',
                'gifted_plan' => $this->unlocks->giftedPlan($user),
                'plans' => ManualEntitlement::PLANS,
                'duration_days' => ManualEntitlement::DURATION_DAYS,
                'limit' => ManualEntitlementService::HISTORY_LIMIT,
            ],
        ]);
    }

    public function store(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403, 'Solo un super administrador puede regalar membresías.');

        $data = $request->validate([
            'plan' => ['required', 'string', Rule::in(ManualEntitlement::PLANS)],
            'days' => ['required', 'integer', Rule::in(ManualEntitlement::DURATION_DAYS)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'plan.in' => 'Elige Premium o Premium Plus.',
            'days.in' => 'Elige una duración de 7, 30, 90 o 180 días.',
            'reason.required' => 'Escribe el motivo del regalo.',
            'reason.min' => 'El motivo debe tener al menos 3 caracteres.',
            'reason.max' => 'El motivo puede tener hasta 500 caracteres.',
        ]);

        $gift = $this->gifts->grant($request, $request->user(), $user, $data['plan'], (int) $data['days'], $data['reason']);

        return response()->json([
            'data' => ManualEntitlementService::present($gift),
            'plan' => $this->unlocks->activePlan($user) ?? 'free',
            'message' => ManualEntitlementService::planLabel($gift->plan).' regalado a '.$user->name
                .' hasta el '.ManualEntitlementService::formatDate($gift->ends_at).'.',
        ], 201);
    }

    public function revoke(Request $request, User $user, int $gift): JsonResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403, 'Solo un super administrador puede revocar regalos de membresía.');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required' => 'Escribe el motivo de la revocación.',
            'reason.min' => 'El motivo debe tener al menos 3 caracteres.',
            'reason.max' => 'El motivo puede tener hasta 500 caracteres.',
        ]);

        $revoked = $this->gifts->revoke($request, $request->user(), $user, $gift, $data['reason']);

        return response()->json([
            'data' => ManualEntitlementService::present($revoked),
            'plan' => $this->unlocks->activePlan($user) ?? 'free',
            'message' => 'Regalo de '.ManualEntitlementService::planLabel($revoked->plan).' revocado.',
        ]);
    }
}
