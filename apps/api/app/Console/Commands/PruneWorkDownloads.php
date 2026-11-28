<?php

namespace App\Console\Commands;

use App\Models\WorkDownload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneWorkDownloads extends Command
{
    protected $signature = 'downloads:prune';

    protected $description = 'Borra los archivos de descargas vencidos y depura el historial antiguo.';

    public function handle(): int
    {
        $disk = Storage::disk(config('downloads.disk'));
        $removed = 0;

        WorkDownload::whereNotNull('path')
            ->where(function ($q) {
                $q->where(fn ($r) => $r->where('status', WorkDownload::STATUS_READY)->where('expires_at', '<', now()))
                    ->orWhereIn('status', [WorkDownload::STATUS_FAILED, WorkDownload::STATUS_EXPIRED]);
            })
            ->chunkById(200, function ($downloads) use ($disk, &$removed) {
                foreach ($downloads as $download) {
                    $disk->delete($download->path);
                    $download->forceFill([
                        'status' => $download->status === WorkDownload::STATUS_READY ? WorkDownload::STATUS_EXPIRED : $download->status,
                        'path' => null,
                    ])->save();
                    $removed++;
                }
            });

        WorkDownload::where('status', WorkDownload::STATUS_PENDING)
            ->where('updated_at', '<', now()->subSeconds((int) config('downloads.pending_timeout_seconds') * 2))
            ->update([
                'status' => WorkDownload::STATUS_FAILED,
                'error' => 'No se pudo preparar la descarga. Inténtalo de nuevo en un momento.',
                'updated_at' => now(),
            ]);

        $purged = WorkDownload::whereNull('path')
            ->where('created_at', '<', now()->subDays((int) config('downloads.audit_retention_days')))
            ->delete();

        $this->info("Archivos borrados: {$removed}. Registros depurados: {$purged}.");

        return self::SUCCESS;
    }
}
