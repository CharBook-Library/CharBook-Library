<?php

namespace App\Services\Identity;

use Carbon\CarbonImmutable;

final class IdentitySession
{
    public function __construct(
        public readonly string $sessionId,
        public readonly string $url,
        public readonly CarbonImmutable $expiresAt,
    ) {}
}
