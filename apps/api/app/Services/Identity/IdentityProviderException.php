<?php

namespace App\Services\Identity;

use RuntimeException;

class IdentityProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $quotaExhausted = false)
    {
        parent::__construct($message);
    }
}
