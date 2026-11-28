<?php

namespace App\Contracts;

use App\Services\Summaries\SummaryResult;

interface SummaryProvider
{
    public function name(): string;

    public function summarize(string $instructions, string $content): SummaryResult;
}
