<?php

namespace App\Services\Summaries;

class SummaryException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $transient = false,
        ?\Throwable $previous = null,
        public readonly bool $providerFault = false,
        public readonly bool $rateLimited = false,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
