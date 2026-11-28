<?php

namespace App\Services\Legal;

use App\Models\ConsentRecord;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class LegalConsentService
{
    public const SOURCES = [
        'web.register',
        'mobile.register',
        'web.legal_dialog',
        'mobile.legal_dialog',
        'web.cookie_banner',
        'web.cookie_settings',
        'web.subscribe_confirm',
        'mobile.subscribe_confirm',
        'web.identity_verification',
    ];

    public const COOKIE_METHODS = ['accept_all_button', 'reject_optional_button', 'save_preferences_button'];

    public function __construct(
        private readonly LegalDocuments $documents,
        private readonly ConsentLedger $ledger,
    ) {}

    public function pendingFor(User $user): array
    {
        return $this->promptFor($user)['pending'];
    }

    public function promptFor(User $user): array
    {
        $pending = [];
        $firstTime = true;

        foreach ((array) config('legal.required_for_account', []) as $type) {
            $latest = $this->latestAcceptance($user, $type);
            if ($latest) {
                $firstTime = false;
            }

            $current = $this->documents->currentMeta($type);
            if (! $current) {
                continue;
            }

            if (! $latest || ($latest->document_version !== $current['version'] && $current['requires_acceptance'])) {
                $pending[] = $type;
            }
        }

        return ['pending' => $pending, 'first_time' => $firstTime];
    }

    public function status(User $user): array
    {
        $documents = [];
        $hasAny = false;

        foreach ((array) config('legal.required_for_account', []) as $type) {
            $current = $this->documents->currentMeta($type);
            $latest = $this->latestAcceptance($user, $type);
            $hasAny = $hasAny || $latest !== null;

            $documents[$type] = [
                'current_version' => $current['version'] ?? null,
                'published_at' => $current['published_at'] ?? null,
                'title' => $current['title'] ?? null,
                'accepted_version' => $latest?->document_version,
                'accepted_at' => $latest?->occurred_at?->toIso8601String(),
            ];
        }

        $pending = $this->pendingFor($user);
        $summaries = [];
        foreach ($pending as $type) {
            $document = $this->documents->current($type);
            if ($document && $document->summary) {
                $summaries[$type] = $document->summary;
            }
        }

        return [
            'pending' => $pending,
            'first_time' => ! $hasAny,
            'documents' => $documents,
            'summaries' => $summaries,
        ];
    }

    public function acceptForUser(User $user, array $types, Request $request, string $source, bool $ageConfirmed = false): array
    {
        $records = [];
        $documents = [];

        foreach (array_values(array_unique(array_diff($types, ['age']))) as $type) {
            $document = $this->documents->current($type);
            if (! $document) {
                throw ValidationException::withMessages([
                    'documents' => ['El documento legal no está disponible en este momento. Inténtalo más tarde.'],
                ]);
            }
            $documents[$type] = $document;
        }

        if ($ageConfirmed) {
            $records[] = $this->ledger->append([
                'user_id' => $user->id,
                'kind' => 'age_declaration',
                'action' => 'acknowledged',
                'choices' => ['minimum_age' => 13, 'guardian_permission_if_minor' => true],
                'method' => 'checkbox',
                'source' => $source,
            ], $this->evidence($request, $user));
        }

        foreach ($documents as $type => $document) {
            $records[] = $this->ledger->append([
                'user_id' => $user->id,
                'kind' => $type,
                'action' => $type === 'privacy' ? 'acknowledged' : 'accepted',
                'legal_document_id' => $document->id,
                'document_version' => $document->version,
                'document_sha256' => $document->content_sha256,
                'method' => 'checkbox',
                'source' => $source,
            ], $this->evidence($request, $user));
        }

        return $records;
    }

    public function recordCookieChoice(?User $user, string $anonymousId, bool $analytics, string $method, string $source, Request $request): ConsentRecord
    {
        $document = $this->documents->current('cookies');
        $subject = $this->ledger->subjectRef($anonymousId);

        $previous = ConsentRecord::query()
            ->where('kind', 'cookies')
            ->where(function ($query) use ($subject, $user) {
                $query->where('subject_ref', $subject);
                if ($user) {
                    $query->orWhere('user_id', $user->id);
                }
            })
            ->orderByDesc('id')
            ->first();

        $previousAnalytics = $previous ? (bool) data_get($previous->choices, 'analytics', false) : null;
        $action = match (true) {
            $previous === null => $analytics ? 'accepted' : 'rejected',
            $previousAnalytics === true && ! $analytics => 'withdrawn',
            default => 'updated',
        };

        return $this->ledger->append([
            'user_id' => $user?->id,
            'subject_ref' => $subject,
            'kind' => 'cookies',
            'action' => $action,
            'legal_document_id' => $document?->id,
            'document_version' => $document?->version,
            'document_sha256' => $document?->content_sha256,
            'choices' => ['necessary' => true, 'analytics' => $analytics],
            'method' => $method,
            'source' => $source,
        ], $this->evidence($request, $user, includeIp: $user !== null));
    }

    public function recordRecurringCharge(User $user, string $plan, float $priceUsd, string $source, Request $request): ConsentRecord
    {
        $terms = $this->documents->current('terms');

        return $this->ledger->append([
            'user_id' => $user->id,
            'kind' => 'recurring_charge',
            'action' => 'accepted',
            'legal_document_id' => $terms?->id,
            'document_version' => $terms?->version,
            'document_sha256' => $terms?->content_sha256,
            'choices' => ['plan' => $plan, 'price_usd' => round($priceUsd, 2), 'interval' => 'month', 'currency' => 'USD'],
            'method' => 'checkbox',
            'source' => $source,
        ], $this->evidence($request, $user));
    }

    public function recordBiometricConsent(User $user, string $documentType, string $provider, Request $request): ConsentRecord
    {
        $privacy = $this->documents->current('privacy');

        return $this->ledger->append([
            'user_id' => $user->id,
            'kind' => 'biometric_identity',
            'action' => 'accepted',
            'legal_document_id' => $privacy?->id,
            'document_version' => $privacy?->version,
            'document_sha256' => $privacy?->content_sha256,
            'choices' => ['document_type' => $documentType, 'provider' => $provider],
            'method' => 'checkbox',
            'source' => 'web.identity_verification',
        ], $this->evidence($request, $user));
    }

    public function normalizeSource(?string $source, string $fallback): string
    {
        return is_string($source) && in_array($source, self::SOURCES, true) ? $source : $fallback;
    }

    private function latestAcceptance(User $user, string $type): ?ConsentRecord
    {
        return ConsentRecord::query()
            ->where('user_id', $user->id)
            ->where('kind', $type)
            ->whereIn('action', ['accepted', 'acknowledged'])
            ->orderByDesc('id')
            ->first(['id', 'document_version', 'occurred_at']);
    }

    private function evidence(Request $request, ?User $user, bool $includeIp = true): array
    {
        return [
            'ip_address' => $includeIp ? $request->ip() : null,
            'user_agent' => $request->userAgent(),
            'email_hmac' => $user ? $this->ledger->emailHmac($user->email) : null,
        ];
    }
}
