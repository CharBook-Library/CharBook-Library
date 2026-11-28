<?php

namespace App\Services\Identity;

use App\Contracts\IdentityProvider;
use App\Models\CreatorIdentityVerification;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ShuftiIdentityProvider implements IdentityProvider
{
    private const BASE = 'https://api.shuftipro.com';
    private const TTL_MINUTES = 60;
    private const RESUME_MINUTES = 50;

    private const STRICT_DOCUMENT = [
        'allow_paper_based' => '1',
        'allow_photocopy' => '0',
        'allow_colorcopy' => '0',
        'allow_black_and_white' => '0',
        'allow_laminated' => '1',
        'allow_screenshot' => '0',
        'allow_cropped' => '0',
        'allow_scanned' => '0',
        'allow_e_document' => '0',
        'allow_handwritten_document' => '0',
    ];

    public function __construct(
        private readonly ?string $clientId,
        private readonly ?string $secretKey,
        private readonly int $monthlyCap,
    ) {}

    public function name(): string
    {
        return 'shufti';
    }

    public function label(): string
    {
        return 'Shufti';
    }

    public function configured(): bool
    {
        return trim((string) $this->clientId) !== '' && trim((string) $this->secretKey) !== '';
    }

    public function monthlyCap(): int
    {
        return $this->monthlyCap;
    }

    public function createSession(CreatorIdentityVerification $verification, string $returnUrl, ?string $callbackUrl): IdentitySession
    {
        $reference = (string) $verification->provider_reference;
        $passport = $verification->document_type === 'passport';

        $payload = array_filter([
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'redirect_url' => str_starts_with($returnUrl, 'https://') ? $returnUrl : null,
            'language' => 'ES',
            'verification_mode' => 'any',
            'allow_offline' => '0',
            'allow_online' => '1',
            'show_results' => '0',
            'show_feedback_form' => '0',
            'decline_on_single_step' => '1',
            'manual_review' => '0',
            'allow_retry' => '1',
            'ttl' => self::TTL_MINUTES,
            'document' => [
                'proof' => '',
                'supported_types' => $passport ? ['passport'] : ['id_card', 'driving_license'],
                'name' => '',
                'dob' => '',
                'document_number' => '',
                'expiry_date' => '',
                'issue_date' => '',
                'backside_proof_required' => $passport ? '0' : '1',
                'allow_offline' => '0',
                'allow_online' => '1',
                'show_ocr_form' => '0',
                'verification_instructions' => self::STRICT_DOCUMENT,
            ],
            'face' => [
                'proof' => '',
                'allow_offline' => '0',
                'allow_online' => '1',
            ],
        ], fn ($value) => $value !== null);

        $response = $this->send('/', $payload);
        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $url = (string) ($data['verification_url'] ?? '');

        if (! $response->successful() || ($data['event'] ?? null) !== 'request.pending' || ! str_starts_with($url, 'https://')) {
            throw new IdentityProviderException(
                'Shufti no creó la verificación (HTTP '.$response->status().'): '.$this->errorText($data),
                $this->quotaError($response->status(), $data),
            );
        }

        if (isset($data['reference']) && ! hash_equals($reference, (string) $data['reference'])) {
            throw new IdentityProviderException('Shufti devolvió una referencia distinta.');
        }

        return new IdentitySession($reference, $url, CarbonImmutable::now()->addMinutes(self::RESUME_MINUTES));
    }

    public function fetchDecision(CreatorIdentityVerification $verification): IdentityDecision
    {
        $reference = (string) $verification->provider_session_id;
        $response = $this->send('/status', ['reference' => $reference]);
        $data = $response->json();

        if (! $response->successful() || ! is_array($data)) {
            throw new IdentityProviderException('Shufti no devolvió el estado (HTTP '.$response->status().').');
        }

        if (isset($data['reference']) && ! hash_equals($reference, (string) $data['reference'])) {
            throw new IdentityProviderException('Shufti devolvió una referencia distinta.');
        }

        $event = (string) ($data['event'] ?? '');

        return match ($event) {
            'verification.accepted' => $this->accepted($data),
            'verification.declined' => IdentityDecision::declined($event, $this->declineCode($data)),
            'request.timeout', 'verification.cancelled', 'request.deleted' => IdentityDecision::expired($event),
            'request.invalid', 'request.unauthorized' => throw new IdentityProviderException('Shufti rechazó la consulta: '.$event.'.'),
            default => IdentityDecision::pending($event !== '' ? $event : 'unknown'),
        };
    }

    public function webhookIsAuthentic(Request $request): bool
    {
        $signature = strtolower(trim((string) $request->header('Signature', '')));
        if (! $this->configured() || $signature === '') {
            return false;
        }

        $body = $request->getContent();
        $secret = (string) $this->secretKey;

        foreach ([hash('sha256', $body.hash('sha256', $secret)), hash('sha256', $body.$secret)] as $expected) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public function webhookSessionId(Request $request): ?string
    {
        $data = json_decode($request->getContent(), true);
        $reference = is_array($data) ? ($data['reference'] ?? null) : null;

        return is_string($reference) && $reference !== '' && strlen($reference) <= 250 ? $reference : null;
    }

    private function accepted(array $data): IdentityDecision
    {
        $document = data_get($data, 'verification_data.document');
        $document = is_array($document) ? $document : [];
        $name = $document['name'] ?? null;
        $types = $document['selected_type'] ?? null;

        return new IdentityDecision(
            state: IdentityDecision::APPROVED,
            providerStatus: 'verification.accepted',
            checksPassed: $this->passed(data_get($data, 'verification_result.document'))
                && $this->passed(data_get($data, 'verification_result.face')),
            birthDate: $this->text($document['dob'] ?? null),
            documentType: is_array($types) ? $this->text($types[0] ?? null) : $this->text($types),
            documentCountry: $this->text($data['country'] ?? null) ?? $this->text($document['country'] ?? null),
            documentNumber: $this->text($document['document_number'] ?? null),
            expiresOn: $this->text($document['expiry_date'] ?? null),
            firstName: is_array($name)
                ? $this->text(trim(($this->text($name['first_name'] ?? null) ?? '').' '.($this->text($name['middle_name'] ?? null) ?? '')))
                : $this->text($name),
            lastName: is_array($name) ? $this->text($name['last_name'] ?? null) : null,
        );
    }

    private function passed(mixed $result): bool
    {
        if (! is_array($result)) {
            return is_scalar($result) && (string) $result === '1';
        }

        $leaves = [];
        array_walk_recursive($result, function ($value) use (&$leaves) {
            if ($value !== null && $value !== '') {
                $leaves[] = $value;
            }
        });

        return $leaves !== [] && collect($leaves)->every(fn ($value) => is_scalar($value) && (string) $value === '1');
    }

    private function declineCode(array $data): string
    {
        $reason = strtolower((string) ($data['declined_reason'] ?? ''));

        return match (true) {
            (bool) preg_match('/under\s?age|minor|too young|minimum age|age limit|age requirement/', $reason) => 'minor',
            str_contains($reason, 'expire') => 'expired_document',
            (bool) preg_match('/face|selfie|liveness|spoof/', $reason) => 'face',
            default => 'document',
        };
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? mb_substr($value, 0, 160) : null;
    }

    private function quotaError(int $status, array $data): bool
    {
        return in_array($status, [402, 403], true)
            && (bool) preg_match('/balance|credit|limit|quota|insufficient|plan|subscription/i', $this->errorText($data));
    }

    private function errorText(array $data): string
    {
        $message = data_get($data, 'error.message') ?? data_get($data, 'message') ?? data_get($data, 'event') ?? '';

        return mb_substr(is_scalar($message) ? (string) $message : '', 0, 200);
    }

    private function send(string $path, array $payload): Response
    {
        try {
            return Http::withBasicAuth((string) $this->clientId, (string) $this->secretKey)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post(self::BASE.$path, $payload);
        } catch (ConnectionException) {
            throw new IdentityProviderException('No se pudo conectar con Shufti.');
        }
    }
}
