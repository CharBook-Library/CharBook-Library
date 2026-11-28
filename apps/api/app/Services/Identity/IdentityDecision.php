<?php

namespace App\Services\Identity;

final class IdentityDecision
{
    public const APPROVED = 'approved';
    public const DECLINED = 'declined';
    public const PENDING = 'pending';
    public const EXPIRED = 'expired';

    public function __construct(
        public readonly string $state,
        public readonly string $providerStatus,
        public readonly bool $checksPassed = false,
        public readonly ?string $birthDate = null,
        public readonly ?string $documentType = null,
        public readonly ?string $documentCountry = null,
        public readonly ?string $documentNumber = null,
        public readonly ?string $expiresOn = null,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly ?string $declineCode = null,
    ) {}

    public static function pending(string $providerStatus): self
    {
        return new self(self::PENDING, $providerStatus);
    }

    public static function expired(string $providerStatus): self
    {
        return new self(self::EXPIRED, $providerStatus);
    }

    public static function declined(string $providerStatus, ?string $declineCode = null): self
    {
        return new self(self::DECLINED, $providerStatus, declineCode: $declineCode);
    }
}
