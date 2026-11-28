<?php

namespace App\Console\Commands;

use App\Services\IdentityVerificationService;
use Illuminate\Console\Command;

class SyncIdentityVerifications extends Command
{
    protected $signature = 'charbook:sync-identity-verifications';

    protected $description = 'Consulta con el proveedor las verificaciones de identidad en curso y vence las abandonadas';

    public function handle(IdentityVerificationService $identity): int
    {
        $result = $identity->syncPending();

        $this->info(sprintf(
            'Revisadas: %d · aprobadas: %d · rechazadas: %d · vencidas: %d',
            $result['checked'],
            $result['approved'],
            $result['rejected'],
            $result['expired'],
        ));

        return self::SUCCESS;
    }
}
