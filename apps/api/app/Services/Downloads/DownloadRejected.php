<?php

namespace App\Services\Downloads;

class DownloadRejected extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }
}
