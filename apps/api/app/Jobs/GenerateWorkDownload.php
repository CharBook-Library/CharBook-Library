<?php

namespace App\Jobs;

use App\Models\WorkDownload;
use App\Services\Downloads\WorkDownloadBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class GenerateWorkDownload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 900;

    public array $backoff = [15];

    public function __construct(public int $downloadId) {}

    public function handle(WorkDownloadBuilder $builder): void
    {
        $lock = Cache::lock('work-download:'.$this->downloadId, $this->timeout + 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $download = WorkDownload::find($this->downloadId);
            if (! $download || $download->status !== WorkDownload::STATUS_PENDING) {
                return;
            }

            $builder->build($download);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        WorkDownload::whereKey($this->downloadId)
            ->where('status', WorkDownload::STATUS_PENDING)
            ->update([
                'status' => WorkDownload::STATUS_FAILED,
                'error' => 'No se pudo preparar la descarga. Inténtalo de nuevo en un momento.',
                'updated_at' => now(),
            ]);
    }
}
