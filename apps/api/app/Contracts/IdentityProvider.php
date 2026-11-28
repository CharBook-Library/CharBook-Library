<?php

namespace App\Contracts;

use App\Models\CreatorIdentityVerification;
use App\Services\Identity\IdentityDecision;
use App\Services\Identity\IdentitySession;
use Illuminate\Http\Request;

interface IdentityProvider
{
    public function name(): string;

    public function label(): string;

    public function configured(): bool;

    public function monthlyCap(): int;

    public function createSession(CreatorIdentityVerification $verification, string $returnUrl, ?string $callbackUrl): IdentitySession;

    public function fetchDecision(CreatorIdentityVerification $verification): IdentityDecision;

    public function webhookIsAuthentic(Request $request): bool;

    public function webhookSessionId(Request $request): ?string;
}
