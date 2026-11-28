<?php

namespace App\Services;

use App\Contracts\IdentityProvider;
use App\Models\CreatorIdentityVerification;
use App\Models\CreatorWallet;
use App\Models\Notification;
use App\Models\User;
use App\Services\Alerts\AlertCenter;
use App\Services\Identity\IdentityDecision;
use App\Services\Identity\IdentityProviderException;
use App\Services\Identity\IdentityProviders;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class IdentityVerificationService
{
    public const DAILY_ATTEMPTS = 2;
    public const MONTHLY_ATTEMPTS = 3;
    public const REFRESH_SECONDS = 15;
    public const STALE_DAYS = 7;
    public const ORPHAN_MINUTES = 10;
    public const RECENT_HOURS = 2;
    public const OLD_CHECK_MINUTES = 60;

    private const NOT_ATTEMPTS = ['create_failed', 'quota_exhausted'];

    private const DECLINE_MESSAGES = [
        'minor' => 'Solo pueden cobrar personas mayores de 18 años.',
        'expired_document' => 'Tu identificación está vencida. Usa una identificación vigente.',
        'document' => 'No pudimos validar tu identificación. Usa una identificación oficial vigente y tómale la foto completa, con buena luz y sin reflejos.',
        'face' => 'La selfie no coincide con la foto de tu identificación o no se tomó en vivo. Tómala tú mismo, de frente y con buena luz.',
        'duplicate' => 'Esta identificación ya está verificada en otra cuenta de CharBook.',
        'stripe_changed' => 'Tu cuenta de cobro en Stripe cambió durante la verificación. Vuelve a verificarte.',
        'birth_date' => 'No pudimos leer tu fecha de nacimiento en la identificación. Inténtalo con otra identificación vigente.',
        'document_number' => 'No pudimos leer el número de tu identificación. Inténtalo de nuevo con la foto completa, con buena luz y sin reflejos.',
        'different_person' => 'Esta identificación no es de la misma persona que ya verificó esta cuenta.',
    ];

    private const GENERIC_DECLINE = 'No pudimos confirmar tu identidad automáticamente. Usa una identificación oficial vigente, con buena luz y sin reflejos, y toma la selfie tú mismo.';

    public function __construct(private readonly IdentityProviders $providers) {}

    public function canSubmit(User $user): bool
    {
        return $user->isCreator()
            || CreatorWallet::where('user_id', $user->id)->where('lifetime_coins', '>', 0)->exists();
    }

    public static function walletVerifiedFor(User $user, ?CreatorWallet $wallet): bool
    {
        return $wallet !== null
            && $wallet->identity_verified_at !== null
            && $user->stripe_account_id
            && hash_equals((string) $wallet->identity_stripe_account_id, (string) $user->stripe_account_id);
    }

    public function isVerified(User $user): bool
    {
        return self::walletVerifiedFor($user, CreatorWallet::where('user_id', $user->id)->first());
    }

    public function minGems(): int
    {
        $coinToUsd = (float) PlatformSettings::get('creator.coin_to_usd');
        $minUsd = (float) PlatformSettings::get('payouts.min_usd');

        return (int) ceil(round($minUsd / max($coinToUsd, 0.000001), 6));
    }

    public function status(User $user, bool $refresh = true): array
    {
        $latest = CreatorIdentityVerification::where('user_id', $user->id)
            ->where(fn ($query) => $query->whereNull('provider_status')->orWhereNotIn('provider_status', self::NOT_ATTEMPTS))
            ->latest('id')
            ->first();
        if ($refresh && $latest?->status === CreatorIdentityVerification::STATUS_PENDING) {
            $latest = $this->refresh($latest);
        }

        $wallet = CreatorWallet::where('user_id', $user->id)->first();
        $minGems = $this->minGems();

        if (self::walletVerifiedFor($user, $wallet)) {
            return [
                'status' => CreatorIdentityVerification::STATUS_APPROVED,
                'verified_at' => $wallet->identity_verified_at->toIso8601String(),
                'document_type' => $latest?->status === CreatorIdentityVerification::STATUS_APPROVED ? $latest->document_type : null,
                'submitted_at' => null,
                'rejection_reason' => null,
                'can_submit' => false,
                'can_resume' => false,
                'needs_bank' => false,
                'needs_earnings' => false,
                'account_changed' => false,
                'available' => true,
                'min_gems' => $minGems,
                'limit_message' => null,
            ];
        }

        $status = $latest?->status === CreatorIdentityVerification::STATUS_APPROVED ? 'none' : ($latest?->status ?? 'none');
        $pending = $status === CreatorIdentityVerification::STATUS_PENDING;
        $canResume = $pending && $this->resumeUrl($latest) !== null;
        $needsBank = ! $user->stripe_account_id;
        $earned = (int) ($wallet?->pending_coins ?? 0) + (int) ($wallet?->available_coins ?? 0);
        $needsEarnings = $earned < $minGems;
        $available = $this->providers->pick() !== null;
        $limit = $canResume ? null : $this->attemptsLimit($user);

        return [
            'status' => $status,
            'verified_at' => null,
            'document_type' => $latest?->document_type,
            'submitted_at' => $latest?->created_at?->toIso8601String(),
            'rejection_reason' => $status === CreatorIdentityVerification::STATUS_REJECTED ? $latest?->rejection_reason : null,
            'can_submit' => ($canResume || ($available && $limit === null)) && ! $needsBank && ! $needsEarnings && $this->canSubmit($user),
            'can_resume' => $canResume,
            'needs_bank' => $needsBank,
            'needs_earnings' => $needsEarnings,
            'account_changed' => $wallet?->identity_verified_at !== null,
            'available' => $available,
            'min_gems' => $minGems,
            'limit_message' => $limit,
        ];
    }

    public function start(User $user, string $documentType): string
    {
        if (! in_array($documentType, CreatorIdentityVerification::DOCUMENT_TYPES, true)) {
            throw ValidationException::withMessages(['document_type' => ['Elige identificación oficial o pasaporte.']]);
        }

        $lock = Cache::lock('identity:start:'.$user->id, 60);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['identity' => ['Ya estamos preparando tu verificación. Espera unos segundos.']]);
        }

        try {
            $pending = CreatorIdentityVerification::where('user_id', $user->id)
                ->where('status', CreatorIdentityVerification::STATUS_PENDING)
                ->latest('id')
                ->first();
            if ($pending) {
                $pending = $this->refresh($pending, true);
                if ($pending->status === CreatorIdentityVerification::STATUS_PENDING) {
                    $url = $this->resumeUrl($pending);
                    if ($url !== null) {
                        return $url;
                    }
                    $this->expire($pending, 'replaced');
                }
            }

            $fresh = User::query()->findOrFail($user->id);
            $this->assertCanStart($fresh);
            $this->assertAttemptsLeft($fresh);

            $skip = [];
            $failed = false;
            while (true) {
                $verification = $this->reserve($fresh, $documentType, $skip, $failed);
                $provider = $this->providers->get($verification->provider);

                try {
                    $session = $provider->createSession($verification, $this->returnUrl(), $this->callbackUrl($provider));
                } catch (\Throwable $e) {
                    $quota = $e instanceof IdentityProviderException && $e->quotaExhausted;
                    $this->expire($verification, $quota ? 'quota_exhausted' : 'create_failed');
                    if ($quota) {
                        $this->providers->markExhausted($provider->name());
                    } else {
                        report($e);
                        $failed = true;
                    }
                    $skip[] = $provider->name();

                    continue;
                }

                $verification->forceFill([
                    'provider_session_id' => mb_substr($session->sessionId, 0, 120),
                    'provider_status' => 'created',
                    'session_url' => $session->url,
                    'session_expires_at' => $session->expiresAt,
                    'checked_at' => now(),
                ])->save();

                return $session->url;
            }
        } finally {
            $lock->release();
        }
    }

    public function refresh(CreatorIdentityVerification $verification, bool $force = false): CreatorIdentityVerification
    {
        if ($verification->status !== CreatorIdentityVerification::STATUS_PENDING) {
            return $verification;
        }

        if (! $verification->provider) {
            $this->expire($verification, 'legacy_manual');

            return $verification->fresh() ?? $verification;
        }

        $provider = $this->providers->get($verification->provider);
        if (! $provider || ! $provider->configured()) {
            if ($verification->created_at?->lt(now()->subDays(self::STALE_DAYS))) {
                $this->expire($verification, 'provider_unavailable');
            }

            return $verification->fresh() ?? $verification;
        }

        if (! $verification->provider_session_id) {
            if ($verification->created_at?->lt(now()->subMinutes(self::ORPHAN_MINUTES))) {
                $this->expire($verification, 'create_failed');
            }

            return $verification->fresh() ?? $verification;
        }

        if (! $force && $verification->checked_at?->gt(now()->subSeconds(self::REFRESH_SECONDS))) {
            return $verification;
        }

        $lock = Cache::lock('identity:refresh:'.$verification->id, 30);
        if (! $lock->get()) {
            return $verification;
        }

        try {
            CreatorIdentityVerification::whereKey($verification->id)->update(['checked_at' => now()]);

            try {
                $decision = $provider->fetchDecision($verification);
            } catch (\Throwable $e) {
                report($e);
                if ($verification->created_at?->lt(now()->subDays(self::STALE_DAYS))) {
                    $this->expire($verification, 'provider_error');
                }

                return $verification->fresh() ?? $verification;
            }

            $this->apply($verification, $decision);
        } finally {
            $lock->release();
        }

        return $verification->fresh() ?? $verification;
    }

    public function apply(CreatorIdentityVerification $verification, IdentityDecision $decision): void
    {
        if ($decision->state === IdentityDecision::PENDING) {
            if ($verification->created_at?->lt(now()->subDays(self::STALE_DAYS))) {
                $this->expire($verification, 'stale');

                return;
            }

            CreatorIdentityVerification::whereKey($verification->id)
                ->where('status', CreatorIdentityVerification::STATUS_PENDING)
                ->update(['provider_status' => mb_substr($decision->providerStatus, 0, 40)]);

            return;
        }

        if ($decision->state === IdentityDecision::EXPIRED) {
            $this->expire($verification, $decision->providerStatus);

            return;
        }

        if ($decision->state === IdentityDecision::DECLINED) {
            $message = $decision->declineCode !== null ? (self::DECLINE_MESSAGES[$decision->declineCode] ?? null) : null;
            $this->reject($verification, $decision, $message ?? self::GENERIC_DECLINE);

            return;
        }

        $this->approve($verification, $decision);
    }

    public function handleWebhook(string $name, Request $request): ?bool
    {
        $provider = $this->providers->get($name);
        if (! $provider || ! $provider->configured()) {
            return null;
        }

        if (! $provider->webhookIsAuthentic($request)) {
            return false;
        }

        $sessionId = $provider->webhookSessionId($request);
        if ($sessionId === null || $sessionId === '') {
            return true;
        }

        $verification = CreatorIdentityVerification::where('provider', $name)
            ->where('provider_session_id', $sessionId)
            ->first();
        if ($verification) {
            $this->refresh($verification, true);
        }

        return true;
    }

    public function syncPending(int $limit = 200): array
    {
        $checked = 0;
        $expired = 0;
        $approved = 0;
        $rejected = 0;

        CreatorIdentityVerification::where('status', CreatorIdentityVerification::STATUS_PENDING)
            ->whereNotNull('provider')
            ->where('created_at', '<', now()->subMinutes(2))
            ->where(fn ($query) => $query
                ->where('created_at', '>=', now()->subHours(self::RECENT_HOURS))
                ->orWhereNull('checked_at')
                ->orWhere('checked_at', '<', now()->subMinutes(self::OLD_CHECK_MINUTES)))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (CreatorIdentityVerification $verification) use (&$checked, &$expired, &$approved, &$rejected) {
                $result = $this->refresh($verification, true);
                $checked++;
                match ($result->status) {
                    CreatorIdentityVerification::STATUS_EXPIRED => $expired++,
                    CreatorIdentityVerification::STATUS_APPROVED => $approved++,
                    CreatorIdentityVerification::STATUS_REJECTED => $rejected++,
                    default => null,
                };
            });

        return compact('checked', 'approved', 'rejected', 'expired');
    }

    public function providerSummary(): array
    {
        return $this->providers->summary();
    }

    private function approve(CreatorIdentityVerification $verification, IdentityDecision $decision): void
    {
        $fingerprints = $this->fingerprints($decision);
        $births = $this->birthFingerprints($decision);
        $fingerprint = $fingerprints[0] ?? null;
        $lock = $fingerprint ? Cache::lock('identity:fingerprint:'.$fingerprint, 20) : null;

        try {
            $lock?->block(10);
        } catch (LockTimeoutException) {
            return;
        }

        try {
            $problem = $this->approvalProblem($verification, $decision, $fingerprints, $births);
            if ($problem !== null) {
                $this->reject($verification, $decision, self::DECLINE_MESSAGES[$problem]);

                return;
            }

            $approved = DB::transaction(function () use ($verification, $decision, $fingerprint, $births) {
                $locked = CreatorIdentityVerification::whereKey($verification->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== CreatorIdentityVerification::STATUS_PENDING) {
                    return null;
                }

                $accountId = User::whereKey($locked->user_id)->value('stripe_account_id');

                $locked->forceFill([
                    'status' => CreatorIdentityVerification::STATUS_APPROVED,
                    'provider_status' => mb_substr($decision->providerStatus, 0, 40),
                    'legal_name' => $this->legalName($decision),
                    'document_type' => $this->documentType($decision->documentType, $locked->document_type),
                    'document_country' => $this->country($decision->documentCountry),
                    'document_last4' => $this->last4($decision->documentNumber),
                    'document_expires_on' => $this->date($decision->expiresOn)?->toDateString(),
                    'over_18' => true,
                    'document_fingerprint' => $fingerprint,
                    'birth_fingerprint' => $births[0] ?? null,
                    'rejection_reason' => null,
                    'reviewed_at' => now(),
                    'session_url' => null,
                ])->save();

                CreatorWallet::firstOrCreate(['user_id' => $locked->user_id]);
                CreatorWallet::where('user_id', $locked->user_id)->update([
                    'identity_verified_at' => now(),
                    'identity_stripe_account_id' => $accountId,
                ]);

                return $locked;
            });
        } finally {
            $lock?->release();
        }

        if ($approved) {
            $this->notify(
                (int) $approved->user_id,
                'identity_approved',
                'Identidad verificada',
                'Ya puedes retirar tus CharGemas a tu cuenta de banco.',
            );
        }
    }

    private function reject(CreatorIdentityVerification $verification, IdentityDecision $decision, string $message): void
    {
        $birth = $this->birthDate($decision->birthDate);

        $rejected = DB::transaction(function () use ($verification, $decision, $message, $birth) {
            $locked = CreatorIdentityVerification::whereKey($verification->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== CreatorIdentityVerification::STATUS_PENDING) {
                return null;
            }

            $locked->forceFill([
                'status' => CreatorIdentityVerification::STATUS_REJECTED,
                'provider_status' => mb_substr($decision->providerStatus, 0, 40),
                'document_type' => $this->documentType($decision->documentType, $locked->document_type),
                'document_country' => $this->country($decision->documentCountry),
                'over_18' => $birth ? $birth->addYears(18)->lte(CarbonImmutable::today()) : null,
                'rejection_reason' => mb_substr($message, 0, 300),
                'reviewed_at' => now(),
                'session_url' => null,
            ])->save();

            return $locked;
        });

        if ($rejected) {
            $this->notify(
                (int) $rejected->user_id,
                'identity_rejected',
                'No pudimos verificar tu identidad',
                "{$message} Puedes intentarlo de nuevo desde Studio → Monetización.",
            );
        }
    }

    private function expire(CreatorIdentityVerification $verification, string $providerStatus): void
    {
        CreatorIdentityVerification::whereKey($verification->id)
            ->where('status', CreatorIdentityVerification::STATUS_PENDING)
            ->update([
                'status' => CreatorIdentityVerification::STATUS_EXPIRED,
                'provider_status' => mb_substr($providerStatus, 0, 40),
                'reviewed_at' => now(),
                'session_url' => null,
            ]);
    }

    private function approvalProblem(CreatorIdentityVerification $verification, IdentityDecision $decision, array $fingerprints, array $births): ?string
    {
        if (! $decision->checksPassed) {
            return 'document';
        }

        $birth = $this->birthDate($decision->birthDate);
        if (! $birth) {
            return 'birth_date';
        }
        if ($birth->addYears(18)->gt(CarbonImmutable::today())) {
            return 'minor';
        }

        $expires = $this->date($decision->expiresOn);
        if ($expires && $expires->lt(CarbonImmutable::today())) {
            return 'expired_document';
        }

        if ($fingerprints === [] || $births === []) {
            return 'document_number';
        }

        $accountId = User::whereKey($verification->user_id)->value('stripe_account_id');
        if (! $accountId || ! hash_equals((string) $verification->stripe_account_id, (string) $accountId)) {
            return 'stripe_changed';
        }

        if (CreatorIdentityVerification::whereIn('document_fingerprint', $fingerprints)
            ->where('status', CreatorIdentityVerification::STATUS_APPROVED)
            ->where('user_id', '!=', $verification->user_id)
            ->exists()) {
            return 'duplicate';
        }

        $previousBirth = CreatorIdentityVerification::where('user_id', $verification->user_id)
            ->where('status', CreatorIdentityVerification::STATUS_APPROVED)
            ->whereNotNull('birth_fingerprint')
            ->latest('id')
            ->value('birth_fingerprint');
        if ($previousBirth !== null && ! in_array($previousBirth, $births, true)) {
            return 'different_person';
        }

        return null;
    }

    private function reserve(User $user, string $documentType, array $skip, bool $failed): CreatorIdentityVerification
    {
        $lock = Cache::lock('identity:quota', 20);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw new HttpException(503, 'Hay muchas verificaciones en curso. Inténtalo en un momento.');
        }

        try {
            $provider = $this->providers->pick($skip);
            if (! $provider) {
                if ($failed) {
                    throw new HttpException(503, 'No pudimos iniciar la verificación. Inténtalo en unos minutos.');
                }

                if ($this->providers->anyConfigured()) {
                    $this->alertQuota();

                    throw ValidationException::withMessages(['identity' => ['Se acabaron las verificaciones gratis de este mes. Podrás verificarte a partir del día 1 del próximo mes.']]);
                }

                throw ValidationException::withMessages(['identity' => ['La verificación de identidad todavía no está disponible. Inténtalo más tarde.']]);
            }

            return CreatorIdentityVerification::forceCreate([
                'user_id' => $user->id,
                'status' => CreatorIdentityVerification::STATUS_PENDING,
                'provider' => $provider->name(),
                'provider_reference' => (string) Str::uuid(),
                'document_type' => $documentType,
                'stripe_account_id' => $user->stripe_account_id,
            ]);
        } finally {
            $lock->release();
        }
    }

    private function assertCanStart(User $user): void
    {
        if (! $user->stripe_account_id) {
            throw ValidationException::withMessages(['identity' => ['Primero conecta tu cuenta bancaria con Stripe; después verifica tu identidad.']]);
        }

        if ($this->isVerified($user)) {
            throw ValidationException::withMessages(['identity' => ['Tu identidad ya está verificada.']]);
        }

        $wallet = CreatorWallet::where('user_id', $user->id)->first();
        $earned = (int) ($wallet?->pending_coins ?? 0) + (int) ($wallet?->available_coins ?? 0);
        $minGems = $this->minGems();
        if ($earned < $minGems) {
            $min = number_format($minGems);
            throw ValidationException::withMessages(['identity' => ["Podrás verificarte cuando juntes {$min} CharGemas, lo mínimo para retirar."]]);
        }
    }

    private function assertAttemptsLeft(User $user): void
    {
        $limit = $this->attemptsLimit($user);
        if ($limit !== null) {
            throw ValidationException::withMessages(['identity' => [$limit]]);
        }
    }

    private function attemptsLimit(User $user): ?string
    {
        $attempts = fn () => CreatorIdentityVerification::where('user_id', $user->id)
            ->whereNotNull('provider')
            ->where(fn ($query) => $query->whereNull('provider_status')->orWhereNotIn('provider_status', self::NOT_ATTEMPTS));

        if ($attempts()->where('created_at', '>=', now()->subDay())->count() >= self::DAILY_ATTEMPTS) {
            return 'Ya intentaste verificarte hoy. Vuelve a intentarlo mañana.';
        }

        [$monthStart] = IdentityProviders::month();
        if ($attempts()->where('created_at', '>=', $monthStart)->count() >= self::MONTHLY_ATTEMPTS) {
            return 'Llegaste al límite de intentos de este mes. Podrás intentarlo de nuevo el día 1 del próximo mes.';
        }

        return null;
    }

    private function resumeUrl(?CreatorIdentityVerification $verification): ?string
    {
        if (! $verification
            || $verification->status !== CreatorIdentityVerification::STATUS_PENDING
            || ! $verification->provider_session_id
            || ! $verification->session_expires_at?->isFuture()
            || ! $this->providers->get($verification->provider)?->configured()) {
            return null;
        }

        try {
            $url = $verification->session_url;
        } catch (\Throwable) {
            return null;
        }

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    private function returnUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/studio/monetizacion?verificacion=1';
    }

    private function callbackUrl(IdentityProvider $provider): ?string
    {
        $url = url('/api/webhooks/identity/'.$provider->name());

        return str_starts_with($url, 'https://') ? $url : null;
    }

    private function alertQuota(): void
    {
        try {
            app(AlertCenter::class)->record(
                'identity.quota_exhausted',
                'medium',
                'identity',
                'No hay verificaciones de identidad disponibles',
                'Los creadores no pueden verificar su identidad ni hacer su primer retiro hasta que un proveedor vuelva a tener verificaciones.',
                'Revisa Admin → Verificación de identidad. El límite gratis se reinicia el día 1; si agregas crédito con el proveedor, sube también su límite mensual en el servidor (DIDIT_MONTHLY_CAP o SHUFTI_MONTHLY_CAP). Un proveedor que falló por falta de crédito se vuelve a intentar solo cada hora.',
                'identity',
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function fingerprints(IdentityDecision $decision): array
    {
        $number = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $decision->documentNumber));
        $birth = $this->birthDate($decision->birthDate);
        if (strlen($number) < 4 || ! $birth) {
            return [];
        }

        $group = $this->documentType($decision->documentType, 'id_card') === 'passport' ? 'passport' : 'id';
        $payload = "identity|{$group}|{$number}|{$birth->toDateString()}";

        return array_map(fn (string $key) => hash_hmac('sha256', $payload, $key), $this->fingerprintKeys());
    }

    private function birthFingerprints(IdentityDecision $decision): array
    {
        $birth = $this->birthDate($decision->birthDate);
        if (! $birth) {
            return [];
        }

        $payload = 'birth|'.$birth->toDateString();

        return array_map(fn (string $key) => hash_hmac('sha256', $payload, $key), $this->fingerprintKeys());
    }

    private function fingerprintKeys(): array
    {
        $keys = [(string) config('app.key')];
        foreach ((array) config('app.previous_keys', []) as $key) {
            if (is_string($key)) {
                $keys[] = trim($key);
            }
        }

        return array_values(array_unique(array_filter($keys, fn (string $key) => $key !== '')));
    }

    private function legalName(IdentityDecision $decision): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', trim(($decision->firstName ?? '').' '.($decision->lastName ?? ''))));

        return $name !== '' ? mb_substr($name, 0, 160) : null;
    }

    private function documentType(?string $type, string $fallback): string
    {
        $type = strtolower((string) $type);

        return match (true) {
            str_contains($type, 'passport') || str_contains($type, 'pasaporte') => 'passport',
            str_contains($type, 'driv') || str_contains($type, 'licen') => 'driving_license',
            $type !== '' => 'id_card',
            default => $fallback,
        };
    }

    private function country(?string $country): ?string
    {
        $country = strtoupper(trim((string) $country));

        return preg_match('/^[A-Z]{2,3}$/', $country) ? $country : null;
    }

    private function last4(?string $number): ?string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $number));

        return strlen($clean) >= 4 ? substr($clean, -4) : null;
    }

    private function birthDate(?string $value): ?CarbonImmutable
    {
        $date = $this->date($value);

        return $date && $date->lte(CarbonImmutable::today()) && $date->year >= 1900 ? $date : null;
    }

    private function date(?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), 'UTC');

        return $date && $date->format('Y-m-d') === substr($value, 0, 10) ? $date : null;
    }

    private function notify(int $userId, string $type, string $title, string $body): void
    {
        try {
            Notification::create([
                'user_id' => $userId,
                'category' => 'system',
                'type' => $type,
                'emoji' => null,
                'title' => $title,
                'body' => $body,
                'link' => '/studio/monetizacion',
                'data' => [],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
