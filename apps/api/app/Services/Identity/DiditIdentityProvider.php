<?php

namespace App\Services\Identity;

use App\Contracts\IdentityProvider;
use App\Models\CreatorIdentityVerification;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class DiditIdentityProvider implements IdentityProvider
{
    private const BASE = 'https://verification.didit.me';
    private const TIMESTAMP_TOLERANCE = 300;
    private const PAYLOAD_TOLERANCE = 900;
    private const DEFAULT_RESUME_MINUTES = 1440;
    private const MAX_RESUME_DAYS = 7;

    public function __construct(
        private readonly ?string $apiKey,
        private readonly ?string $webhookSecret,
        private readonly ?string $workflowId,
        private readonly int $monthlyCap,
    ) {}

    public function name(): string
    {
        return 'didit';
    }

    public function label(): string
    {
        return 'Didit';
    }

    public function configured(): bool
    {
        return trim((string) $this->apiKey) !== '' && trim((string) $this->workflowId) !== '';
    }

    public function monthlyCap(): int
    {
        return $this->monthlyCap;
    }

    public function createSession(CreatorIdentityVerification $verification, string $returnUrl, ?string $callbackUrl): IdentitySession
    {
        $reference = (string) $verification->provider_reference;

        $response = $this->send(fn (PendingRequest $http) => $http->post(self::BASE.'/v3/session/', [
            'workflow_id' => trim((string) $this->workflowId),
            'vendor_data' => $reference,
            'callback' => $returnUrl,
            'language' => 'es',
        ]));

        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $sessionId = (string) ($data['session_id'] ?? '');
        $url = (string) ($data['url'] ?? '');

        if (! $response->successful() || ! $this->validSessionId($sessionId) || ! str_starts_with($url, 'https://')) {
            $detail = $this->errorText($data);

            throw new IdentityProviderException(
                'Didit no creó la verificación (HTTP '.$response->status().'): '.$detail,
                in_array($response->status(), [400, 402, 403], true)
                    && (bool) preg_match('/credit|balance|insufficient|saldo|quota|limit/i', $detail),
            );
        }

        if (isset($data['vendor_data']) && ! hash_equals($reference, (string) $data['vendor_data'])) {
            throw new IdentityProviderException('Didit devolvió una referencia distinta.');
        }

        return new IdentitySession($sessionId, $url, $this->resumeUntil($data['expires_at'] ?? null));
    }

    public function fetchDecision(CreatorIdentityVerification $verification): IdentityDecision
    {
        $sessionId = (string) $verification->provider_session_id;
        if (! $this->validSessionId($sessionId)) {
            throw new IdentityProviderException('La sesión de Didit no es válida.');
        }

        $response = $this->send(fn (PendingRequest $http) => $http->get(self::BASE.'/v3/session/'.$sessionId.'/decision/'));
        if ($response->status() === 404) {
            return IdentityDecision::expired('not_found');
        }

        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            throw new IdentityProviderException('Didit no devolvió la decisión (HTTP '.$response->status().').');
        }

        if (isset($data['session_id']) && ! hash_equals($sessionId, (string) $data['session_id'])) {
            throw new IdentityProviderException('Didit devolvió una sesión distinta.');
        }

        if (app()->isProduction() && (($data['environment'] ?? 'live') !== 'live' || ! empty($data['sandbox_scenario']))) {
            throw new IdentityProviderException('Didit devolvió una sesión de prueba en producción.');
        }

        $status = (string) ($data['status'] ?? '');

        return match ($status) {
            'Approved' => $this->approved($data),
            'Declined' => IdentityDecision::declined($status, $this->declineCode($data)),
            'In Review' => IdentityDecision::declined($status),
            'Expired', 'Abandoned', 'Kyc Expired' => IdentityDecision::expired($status),
            default => IdentityDecision::pending($status !== '' ? $status : 'unknown'),
        };
    }

    public function webhookIsAuthentic(Request $request): bool
    {
        $secret = (string) $this->webhookSecret;
        $timestamp = trim((string) $request->header('X-Timestamp', ''));
        if ($secret === '' || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            return false;
        }

        $raw = $request->getContent();
        $decoded = json_decode($raw, false);
        if (! $decoded instanceof \stdClass) {
            return false;
        }

        $sent = $decoded->timestamp ?? null;
        if ($sent !== null && (! is_numeric($sent) || abs(time() - (int) $sent) > self::PAYLOAD_TOLERANCE)) {
            return false;
        }

        $canonical = json_encode($this->canonical($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($canonical) && $this->signatureMatches($request, 'X-Signature-V2', hash_hmac('sha256', $canonical, $secret))) {
            return true;
        }

        return $this->signatureMatches($request, 'X-Signature', hash_hmac('sha256', $raw, $secret));
    }

    public function webhookSessionId(Request $request): ?string
    {
        $data = json_decode($request->getContent(), true);
        $sessionId = is_array($data) ? ($data['session_id'] ?? null) : null;

        return is_string($sessionId) && $this->validSessionId($sessionId) ? $sessionId : null;
    }

    private function approved(array $data): IdentityDecision
    {
        $ids = $this->items($data['id_verifications'] ?? null);
        $document = $ids[0] ?? [];

        return new IdentityDecision(
            state: IdentityDecision::APPROVED,
            providerStatus: 'Approved',
            checksPassed: $this->allApproved($ids)
                && $this->allApproved($this->items($data['liveness_checks'] ?? null))
                && $this->allApproved($this->items($data['face_matches'] ?? null)),
            birthDate: $this->text($document['date_of_birth'] ?? null),
            documentType: $this->text($document['document_type'] ?? null),
            documentCountry: $this->text($document['issuing_state'] ?? null),
            documentNumber: $this->text($document['document_number'] ?? null),
            expiresOn: $this->text($document['expiration_date'] ?? null),
            firstName: $this->text($document['first_name'] ?? null),
            lastName: $this->text($document['last_name'] ?? null),
        );
    }

    private function declineCode(array $data): string
    {
        $ids = $this->items($data['id_verifications'] ?? null);
        $faces = array_merge(
            $this->items($data['liveness_checks'] ?? null),
            $this->items($data['face_matches'] ?? null),
        );
        $risks = strtoupper((string) json_encode(collect($ids)->pluck('warnings')->all()));
        $declined = fn (array $items) => collect($items)->contains(fn (array $item) => ($item['status'] ?? null) === 'Declined');

        return match (true) {
            str_contains($risks, 'EXPIRED') => 'expired_document',
            (bool) preg_match('/MINIMUM_AGE|UNDER_?AGE|MINOR/', $risks) => 'minor',
            $declined($ids) => 'document',
            $declined($faces) => 'face',
            default => 'document',
        };
    }

    private function items(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function allApproved(array $items): bool
    {
        return $items !== [] && collect($items)->every(fn (array $item) => ($item['status'] ?? null) === 'Approved');
    }

    private function canonical(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            $sorted = new \stdClass();
            foreach ($properties as $key => $item) {
                $sorted->{$key} = $this->canonical($item);
            }

            return $sorted;
        }

        if (is_array($value)) {
            return array_map(fn ($item) => $this->canonical($item), $value);
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 1e15) {
            return (int) $value;
        }

        return $value;
    }

    private function signatureMatches(Request $request, string $header, string $expected): bool
    {
        foreach ([$header, $header.'-Previous'] as $name) {
            $given = strtolower(trim((string) $request->header($name, '')));
            if ($given !== '' && hash_equals($expected, $given)) {
                return true;
            }
        }

        return false;
    }

    private function resumeUntil(mixed $expiresAt): CarbonImmutable
    {
        $fallback = CarbonImmutable::now()->addMinutes(self::DEFAULT_RESUME_MINUTES);
        if (! is_string($expiresAt) || trim($expiresAt) === '') {
            return $fallback;
        }

        try {
            $expires = CarbonImmutable::parse($expiresAt)->subMinutes(5);
        } catch (\Throwable) {
            return $fallback;
        }

        if ($expires->lte(CarbonImmutable::now())) {
            return $fallback;
        }

        return $expires->min(CarbonImmutable::now()->addDays(self::MAX_RESUME_DAYS));
    }

    private function validSessionId(string $sessionId): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9-]{8,120}$/', $sessionId);
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? mb_substr($value, 0, 160) : null;
    }

    private function errorText(array $data): string
    {
        $detail = $data['detail'] ?? $data['message'] ?? $data['error'] ?? '';
        if (is_array($detail)) {
            $detail = json_encode($detail, JSON_UNESCAPED_UNICODE) ?: '';
        }

        return mb_substr(is_scalar($detail) ? (string) $detail : '', 0, 200);
    }

    private function send(callable $call): Response
    {
        try {
            return $call(Http::withHeaders(['x-api-key' => (string) $this->apiKey])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15));
        } catch (ConnectionException) {
            throw new IdentityProviderException('No se pudo conectar con Didit.');
        }
    }
}
