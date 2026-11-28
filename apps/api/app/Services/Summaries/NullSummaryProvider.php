<?php

namespace App\Services\Summaries;

use App\Contracts\SummaryProvider;

class NullSummaryProvider implements SummaryProvider
{
    public function name(): string
    {
        return 'null';
    }

    public function summarize(string $instructions, string $content): SummaryResult
    {
        throw new SummaryException('No hay un proveedor de resúmenes configurado.');
    }
}
