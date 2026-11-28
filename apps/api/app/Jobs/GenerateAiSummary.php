<?php

namespace App\Jobs;

use App\Models\AiSummary;
use App\Services\Summaries\AiSummaries;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class GenerateAiSummary implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    public array $backoff = [10, 30];

    public function __construct(public int $summaryId) {}

    public function handle(AiSummaries $summaries): void
    {
        $lock = Cache::lock('ai-summary:'.$this->summaryId, $this->timeout);
        if (! $lock->get()) {
            return;
        }

        try {
            $row = AiSummary::find($this->summaryId);
            if (! $row || $row->status !== AiSummary::STATUS_PENDING) {
                return;
            }

            $summaries->generate($row);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $row = AiSummary::find($this->summaryId);
        if ($row && $row->status === AiSummary::STATUS_PENDING) {
            app(AiSummaries::class)->fail($row, 'No se pudo generar el resumen. Inténtalo de nuevo en unos minutos.');
        }
    }
}
