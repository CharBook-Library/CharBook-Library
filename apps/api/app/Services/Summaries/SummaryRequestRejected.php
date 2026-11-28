<?php

namespace App\Services\Summaries;

class SummaryRequestRejected extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message);
    }
}
