<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreatorWallet;
use App\Models\ManualEntitlement;
use App\Models\User;
use App\Services\AccountStatusService;
use App\Services\CreatorLedgerService;
use App\Services\PayoutService;
use App\Services\PlatformSettings;
use App\Services\UnlockService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class UserAdminController extends Controller
{
    /** Roles asignables (excluye super_admin si no eres super). */
    private function assignableRoles(User $actor): array
    {
        if ($actor->hasRole('super_admin')) {
            return ['super_admin', 'admin', 'moderator', 'creator', 'reader'];
        }

        return ['moderator', 'creator', 'reader'];
    }

    /**
     * GET /api/admin/users
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::query()
            ->withCount(['reviews', 'favorites'])
            ->with('roles:id,name')
            // Precarga published_books_as_creator_exists (roles ya cargados) para
            // que creator_level no consulte por fila.
            ->withCreatorLevelData();

        if ($search = $request->input('search')) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            $query->where(function ($w) use ($like) {
                $w->where('name', 'ILIKE', $like)
                  ->orWhere('email', 'ILIKE', $like)
                  ->orWhere('username', 'ILIKE', $like);
            });
        }

        if ($role = $request->input('role')) {
            $query->whereHas('roles', fn($q) => $q->where('name', $role));
        }

        if ($accountStatus = $request->input('account_status')) {
            abort_unless(in_array($accountStatus, User::ACCOUNT_STATUSES, true), 422, 'Estado de cuenta no permitido.');
            $query->where('account_status', $accountStatus);
        }

        $query->latest('created_at');

        $users = $query->paginate(25)->withQueryString();

        $actor = $request->user();
        $showGems = (bool) $actor?->hasRole('super_admin');
        $accountStatus = app(AccountStatusService::class);
        $wallets = $showGems
            ? CreatorWallet::whereIn('user_id', $users->getCollection()->pluck('id'))
                ->get(['user_id', 'available_coins', 'pending_coins'])
                ->keyBy('user_id')
            : collect();
        $settlement = $showGems ? app(PayoutService::class)->settlement() : null;
        $unlocks = app(UnlockService::class);

        return response()->json([
            'data' => $users->map(fn(User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'avatar' => $u->avatar,
                'created_at' => $u->created_at?->toIso8601String(),
                'locale' => $u->locale ?? 'es',
                'trust_score' => $u->trust_score ?? 25,
                'creator_status' => $u->creator_status ?? 'none',
                'creator_tier' => $u->creator_tier ?? 'none',
                'creator_level' => $u->creator_level,
                'subscription_tier' => $u->subscription_tier ?? 'free',
                'plan' => $unlocks->activePlan($u) ?? 'free',
                'membership_gift' => $this->currentMembershipGift($u),
                'account_status' => $u->account_status ?? User::ACCOUNT_ACTIVE,
                'account_status_changed_at' => $u->account_status_changed_at?->toIso8601String(),
                'account_status_expires_at' => $u->account_status_expires_at?->toIso8601String(),
                'roles' => $u->roles->pluck('name'),
                'reviews_count' => $u->reviews_count ?? 0,
                'favorites_count' => $u->favorites_count ?? 0,
                'creator_gems' => $showGems && $u->creator_status === 'approved' && $u->roles->contains('name', 'creator')
                    ? [
                        'available' => (int) ($wallets->get($u->id)?->available_coins ?? 0),
                        'pending' => (int) ($wallets->get($u->id)?->pending_coins ?? 0),
                        'can_receive' => $u->id !== $actor->id
                            && $accountStatus->snapshot($u)['account_status'] === User::ACCOUNT_ACTIVE,
                    ]
                    : null,
            ]),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'gems' => $settlement
                    ? [
                        'usd_per_gem' => (float) PlatformSettings::get('creator.coin_to_usd'),
                        'currency' => $settlement['currency'],
                        'exchange_rate' => $settlement['rate'],
                    ]
                    : null,
            ],
        ]);
    }

    /**
     * GET /api/admin/users/{user}
     */
    public function show(User $user): JsonResponse
    {
        $user->load('roles:id,name');
        $user->loadCount(['reviews', 'favorites', 'followers', 'following', 'anthologies']);

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'bio' => $user->bio,
                'is_public_profile' => $user->is_public_profile,
                'locale' => $user->locale ?? 'es',
                'trust_score' => $user->trust_score ?? 25,
                'creator_status' => $user->creator_status ?? 'none',
                'creator_tier' => $user->creator_tier ?? 'none',
                'creator_level' => $user->creator_level,
                'subscription_tier' => $user->subscription_tier ?? 'free',
                'account_status' => $user->account_status ?? User::ACCOUNT_ACTIVE,
                'account_status_reason' => $user->account_status_reason,
                'account_status_changed_at' => $user->account_status_changed_at?->toIso8601String(),
                'account_status_expires_at' => $user->account_status_expires_at?->toIso8601String(),
                'account_status_changed_by' => $user->account_status_changed_by,
                'roles' => $user->roles->pluck('name'),
                'created_at' => $user->created_at?->toIso8601String(),
                'stats' => [
                    'reviews' => $user->reviews_count,
                    'favorites' => $user->favorites_count,
                    'followers' => $user->followers_count,
                    'following' => $user->following_count,
                    'anthologies' => $user->anthologies_count,
                ],
            ],
        ]);
    }

    /**
     * PATCH /api/admin/users/{user}/roles
     * Asigna o quita un rol. Body: { role: 'admin', action: 'assign'|'remove' }
     */
    public function updateRoles(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();

        $data = $request->validate([
            'role' => 'required|string',
            'action' => 'required|in:assign,remove',
        ]);

        $assignable = $this->assignableRoles($actor);
        if (! in_array($data['role'], $assignable, true)) {
            return response()->json([
                'message' => 'No puedes asignar/quitar ese rol.',
            ], 403);
        }

        // Solo super_admin puede tocar a otro super_admin
        if ($user->hasRole('super_admin') && ! $actor->hasRole('super_admin')) {
            return response()->json(['message' => 'No puedes modificar a un super admin.'], 403);
        }

        // Nadie se puede degradar a sí mismo del último super_admin
        if ($data['action'] === 'remove'
            && $data['role'] === 'super_admin'
            && $user->id === $actor->id) {
            return response()->json([
                'message' => 'No puedes quitarte el rol super_admin a ti mismo.',
            ], 422);
        }

        if ($data['action'] === 'assign') {
            $user->assignRole($data['role']);

            // Si asignamos rol "creator" manualmente desde el panel, también
            // marcamos su creator_status como "approved" para que pase los
            // checks de la app (is_creator, gates al Studio, etc.).
            if ($data['role'] === 'creator' && $user->creator_status !== 'approved') {
                $user->forceFill(['creator_status' => 'approved'])->save();
            }
        } else {
            $user->removeRole($data['role']);

            // Espejo simétrico: quitar el rol creator regresa el status a "none"
            // para que la UI no quede en un estado intermedio confuso.
            if ($data['role'] === 'creator') {
                $user->forceFill(['creator_status' => 'none'])->save();
            }
        }

        $user->load('roles:id,name');

        \App\Services\AuditLogger::log(
            $request,
            'user.roles_change',
            entityType: 'user',
            entityId: $user->id,
            entityLabel: $user->name,
            reason: "{$data['action']} rol '{$data['role']}'",
            after: ['roles' => $user->roles->pluck('name')->all()],
        );

        return response()->json([
            'roles' => $user->roles->pluck('name'),
            'message' => $data['action'] === 'assign'
                ? "Rol '{$data['role']}' asignado."
                : "Rol '{$data['role']}' quitado.",
        ]);
    }

    /**
     * PATCH /api/admin/users/{user}/creator-tier
     * Body: { level: 'none'|'basic'|'verified'|'featured' }  (preferido)
     *    o  { tier:  'none'|'featured' }                      (legacy, compat)
     *
     * `creator_level` es la FUENTE DE VERDAD del reparto de ingresos. El badge
     * visual `creator_tier` ('featured'|'none') se DERIVA del nivel. Así, lo que
     * administra el panel coincide exactamente con el % que aplica el sistema.
     */
    public function updateCreatorTier(Request $request, User $user): JsonResponse
    {
        if (! $request->user()->hasRole('super_admin')) {
            return response()->json(['message' => 'Solo super admin puede cambiar el nivel económico.'], 403);
        }

        $data = $request->validate([
            'level' => 'required_without:tier|in:none,basic,verified,featured',
            'tier' => 'required_without:level|in:none,featured',
        ]);

        // Legacy 'tier' → nivel económico equivalente.
        $level = $data['level'] ?? ($data['tier'] === 'featured' ? 'featured' : 'none');

        // El badge dorado se deriva del nivel; el reparto lo lee de creator_level.
        $user->forceFill([
            'creator_level' => $level,
            'creator_tier' => $level === 'featured' ? 'featured' : 'none',
        ]);
        if ($level !== 'none') {
            $user->forceFill(['creator_status' => 'approved']);
        }
        $user->save();

        if ($level !== 'none' && ! $user->hasRole('creator')) {
            $user->assignRole('creator');
        }

        // % real según los settings vigentes (no hardcodeado).
        $pct = PlatformSettings::creatorSharePct($user->creator_level);

        return response()->json([
            'creator_level' => $user->creator_level,
            'creator_tier' => $user->creator_tier,
            'creator_status' => $user->creator_status,
            'revenue_share_pct' => $pct,
            'message' => "Nivel económico actualizado a {$level} ({$pct}% para el creador).",
        ]);
    }

    private function currentMembershipGift(User $user): ?array
    {
        $gift = $user->activeManualEntitlements
            ->sortByDesc(fn (ManualEntitlement $gift) => $gift->ends_at?->getTimestamp() ?? 0)
            ->first();

        return $gift
            ? [
                'id' => $gift->id,
                'plan' => $gift->plan,
                'starts_at' => $gift->starts_at?->toIso8601String(),
                'ends_at' => $gift->ends_at?->toIso8601String(),
            ]
            : null;
    }

    public function updateAccountStatus(
        Request $request,
        User $user,
        AccountStatusService $accountStatus,
    ): JsonResponse {
        $data = $request->validate([
            'status' => ['required', 'string', \Illuminate\Validation\Rule::in(User::ACCOUNT_STATUSES)],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'suspended_until' => ['nullable', 'date', 'after:now'],
        ]);

        $updated = $accountStatus->changeStatus(
            $request,
            $request->user(),
            $user,
            $data['status'],
            trim($data['reason']),
            isset($data['suspended_until'])
                ? \Illuminate\Support\Carbon::parse($data['suspended_until'])
                : null,
        );

        return response()->json([
            'account_status' => $updated->account_status,
            'account_status_reason' => $updated->account_status_reason,
            'account_status_changed_at' => $updated->account_status_changed_at?->toIso8601String(),
            'account_status_expires_at' => $updated->account_status_expires_at?->toIso8601String(),
            'account_status_changed_by' => $updated->accountStatusChangedBy
                ? [
                    'id' => $updated->accountStatusChangedBy->id,
                    'name' => $updated->accountStatusChangedBy->name,
                ]
                : null,
            'message' => match ($updated->account_status) {
                User::ACCOUNT_ACTIVE => 'Cuenta reactivada.',
                User::ACCOUNT_BANNED => 'Cuenta inhabilitada.',
                default => 'Cuenta suspendida.',
            },
        ]);
    }

    public function grantCoins(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return response()->json(['message' => 'Solo super admin puede enviar CharCoins.'], 403);
        }

        $data = $request->validate([
            'currency' => 'required|in:reward',
            'amount' => 'required|integer|min:1|max:100000',
            'reason' => 'nullable|string|max:240',
        ], [
            'currency.in' => 'Los regalos se envían como CharCoins de regalo: no generan pagos a creadores.',
        ]);

        $amount = (int) $data['amount'];
        $currency = $data['currency'];

        $transaction = app(WalletService::class)->move(
            $user->id,
            $currency,
            $amount,
            'admin_adjust',
            'admin-grant:' . $actor->id . ':' . $user->id . ':' . Str::uuid(),
            [
                'admin_id' => $actor->id,
                'reason' => $data['reason'] ?? null,
                'source' => 'admin_users_panel',
            ],
        );

        return response()->json([
            'transaction_id' => $transaction->id,
            'currency' => $currency,
            'amount' => $amount,
            'balance_after' => $transaction->balance_after,
            'message' => "{$amount} CharCoins de regalo enviados a {$user->name}.",
        ]);
    }

    public function grantGems(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return response()->json(['message' => 'Solo super admin puede enviar CharGemas.'], 403);
        }

        $data = $request->validate([
            'amount' => 'required|integer|min:1|max:100000',
            'reason' => 'required|string|min:3|max:240',
            'idempotency_key' => 'required|uuid',
        ], [
            'amount.min' => 'Envía al menos 1 CharGema.',
            'amount.max' => 'Puedes enviar hasta 100,000 CharGemas por envío.',
            'reason.required' => 'Escribe el motivo del envío.',
            'reason.min' => 'El motivo debe tener al menos 3 caracteres.',
        ]);

        if ($user->id === $actor->id) {
            return response()->json(['message' => 'No puedes enviarte CharGemas a ti mismo.'], 422);
        }

        if (! $user->isCreator()) {
            return response()->json(['message' => 'Solo puedes enviar CharGemas a creadores.'], 422);
        }

        if (app(AccountStatusService::class)->effectiveStatus($user) !== User::ACCOUNT_ACTIVE) {
            return response()->json(['message' => 'La cuenta de este creador no está activa.'], 422);
        }

        $amount = (int) $data['amount'];
        $reason = trim($data['reason']);

        $transaction = app(CreatorLedgerService::class)->creditAdminGrant(
            $user->id,
            $amount,
            'admin-gems:' . $actor->id . ':' . $user->id . ':' . strtolower($data['idempotency_key']),
            [
                'admin_id' => $actor->id,
                'reason' => $reason,
                'source' => 'admin_users_panel',
            ],
        );

        $wallet = CreatorWallet::where('user_id', $user->id)->first();
        $usd = round($amount * (float) PlatformSettings::get('creator.coin_to_usd'), 2);

        if ($transaction->wasRecentlyCreated) {
            \App\Services\AuditLogger::log(
                $request,
                'user.gems_grant',
                entityType: 'user',
                entityId: $user->id,
                entityLabel: $user->name,
                reason: $reason,
                after: [
                    'amount' => $amount,
                    'usd' => $usd,
                    'transaction_id' => $transaction->id,
                    'available_gems' => (int) ($wallet?->available_coins ?? 0),
                ],
            );
        }

        return response()->json([
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'usd_value' => $usd,
            'creator_gems' => [
                'available' => (int) ($wallet?->available_coins ?? 0),
                'pending' => (int) ($wallet?->pending_coins ?? 0),
            ],
            'duplicate' => ! $transaction->wasRecentlyCreated,
            'message' => number_format($amount) . ' CharGemas (' . number_format($usd, 2) . " USD) enviadas a {$user->name}.",
        ]);
    }
}
