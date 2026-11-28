<?php

namespace App\Services;

use App\Models\ManualEntitlement;
use App\Models\Notification;
use App\Models\User;
use App\Notifications\MembershipGiftNotification;
use Carbon\CarbonInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManualEntitlementService
{
    public const HISTORY_LIMIT = 50;

    public function grant(Request $request, User $actor, User $target, string $plan, int $days, string $reason): ManualEntitlement
    {
        abort_unless($actor->hasRole('super_admin'), 403, 'Solo un super administrador puede regalar membresías.');

        if (! in_array($plan, ManualEntitlement::PLANS, true)) {
            throw ValidationException::withMessages(['plan' => ['Elige Premium o Premium Plus.']]);
        }

        if (! in_array($days, ManualEntitlement::DURATION_DAYS, true)) {
            throw ValidationException::withMessages(['days' => ['Elige una duración de 7, 30, 90 o 180 días.']]);
        }

        if ($actor->is($target)) {
            throw ValidationException::withMessages(['user' => ['No puedes regalarte una membresía a ti mismo.']]);
        }

        $gift = DB::transaction(function () use ($request, $actor, $target, $plan, $days, $reason): ManualEntitlement {
            $locked = User::query()->lockForUpdate()->findOrFail($target->id);

            if (ManualEntitlement::where('user_id', $locked->id)->notEnded()->exists()) {
                throw new HttpResponseException(response()->json([
                    'code' => 'manual_entitlement_already_active',
                    'message' => 'Este usuario ya tiene un regalo de membresía vigente. Revócalo antes de otorgar otro.',
                ], 409));
            }

            $startsAt = now()->startOfSecond();

            $gift = ManualEntitlement::forceCreate([
                'user_id' => $locked->id,
                'plan' => $plan,
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addDays($days),
                'reason' => $reason,
                'granted_by' => $actor->id,
            ]);

            Notification::create([
                'user_id' => $locked->id,
                'category' => 'system',
                'type' => 'membership_gift',
                'emoji' => null,
                'title' => 'Te regalaron '.self::planLabel($plan),
                'body' => 'Disfruta '.self::planLabel($plan).' sin costo hasta el '.self::formatDate($gift->ends_at).'.',
                'link' => '/ajustes/suscripciones',
                'data' => [
                    'gift_id' => $gift->id,
                    'plan' => $plan,
                    'ends_at' => $gift->ends_at->toIso8601String(),
                ],
            ]);

            AuditLogger::log(
                $request,
                'user.membership_gift_granted',
                entityType: 'user',
                entityId: $locked->id,
                entityLabel: $locked->name,
                reason: $reason,
                after: self::snapshot($gift),
            );

            return $gift;
        });

        $this->sendMail($target, new MembershipGiftNotification(MembershipGiftNotification::GRANTED, $gift->plan, $gift->ends_at));

        return $gift->load(['grantedBy:id,name', 'revokedBy:id,name']);
    }

    public function revoke(Request $request, User $actor, User $target, int $giftId, string $reason): ManualEntitlement
    {
        abort_unless($actor->hasRole('super_admin'), 403, 'Solo un super administrador puede revocar regalos de membresía.');

        $gift = DB::transaction(function () use ($request, $actor, $target, $giftId, $reason): ManualEntitlement {
            $gift = ManualEntitlement::query()
                ->where('user_id', $target->id)
                ->lockForUpdate()
                ->find($giftId);

            abort_if($gift === null, 404, 'Regalo de membresía no encontrado.');

            if ($gift->revoked_at !== null || $gift->ends_at->lte(now())) {
                throw new HttpResponseException(response()->json([
                    'code' => 'manual_entitlement_not_active',
                    'message' => 'Este regalo ya terminó o fue revocado.',
                ], 409));
            }

            $before = self::snapshot($gift);

            $gift->forceFill([
                'revoked_at' => now(),
                'revoked_by' => $actor->id,
                'revoke_reason' => $reason,
            ])->save();

            Notification::create([
                'user_id' => $target->id,
                'category' => 'system',
                'type' => 'membership_gift_revoked',
                'emoji' => null,
                'title' => 'Tu regalo de '.self::planLabel($gift->plan).' terminó',
                'body' => 'Se retiró tu regalo de '.self::planLabel($gift->plan).'. Si tienes una suscripción pagada, sigue activa.',
                'link' => '/ajustes/suscripciones',
                'data' => [
                    'gift_id' => $gift->id,
                    'plan' => $gift->plan,
                ],
            ]);

            AuditLogger::log(
                $request,
                'user.membership_gift_revoked',
                entityType: 'user',
                entityId: $target->id,
                entityLabel: $target->name,
                reason: $reason,
                before: $before,
                after: self::snapshot($gift),
            );

            return $gift;
        });

        $this->sendMail($target, new MembershipGiftNotification(MembershipGiftNotification::REVOKED, $gift->plan, $gift->ends_at));

        return $gift->load(['grantedBy:id,name', 'revokedBy:id,name']);
    }

    public function history(User $target): Collection
    {
        return ManualEntitlement::query()
            ->where('user_id', $target->id)
            ->with(['grantedBy:id,name', 'revokedBy:id,name'])
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->map(fn (ManualEntitlement $gift) => self::present($gift));
    }

    public static function present(ManualEntitlement $gift): array
    {
        return [
            'id' => $gift->id,
            'plan' => $gift->plan,
            'status' => $gift->status(),
            'starts_at' => $gift->starts_at?->toIso8601String(),
            'ends_at' => $gift->ends_at?->toIso8601String(),
            'reason' => $gift->reason,
            'granted_by' => $gift->grantedBy
                ? ['id' => $gift->grantedBy->id, 'name' => $gift->grantedBy->name]
                : null,
            'created_at' => $gift->created_at?->toIso8601String(),
            'revoked_at' => $gift->revoked_at?->toIso8601String(),
            'revoked_by' => $gift->revokedBy
                ? ['id' => $gift->revokedBy->id, 'name' => $gift->revokedBy->name]
                : null,
            'revoke_reason' => $gift->revoke_reason,
        ];
    }

    public static function planLabel(string $plan): string
    {
        return $plan === 'premium_plus' ? 'Premium Plus' : 'Premium';
    }

    public static function formatDate(CarbonInterface $date): string
    {
        return $date->copy()
            ->setTimezone((string) config('legal.timezone', 'America/Mexico_City'))
            ->locale('es')
            ->isoFormat('D [de] MMMM [de] YYYY');
    }

    private static function snapshot(ManualEntitlement $gift): array
    {
        return [
            'gift_id' => $gift->id,
            'plan' => $gift->plan,
            'starts_at' => $gift->starts_at?->toIso8601String(),
            'ends_at' => $gift->ends_at?->toIso8601String(),
            'revoked_at' => $gift->revoked_at?->toIso8601String(),
            'revoked_by' => $gift->revoked_by,
        ];
    }

    private function sendMail(User $user, MembershipGiftNotification $notification): void
    {
        try {
            $user->notify($notification);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
