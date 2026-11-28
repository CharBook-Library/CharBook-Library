<?php

namespace App\Console\Commands;

use App\Services\Alerts\AlertCenter;
use App\Services\Health\HealthCheckService;
use Illuminate\Console\Command;

/**
 * Sincroniza el centro de alertas: registra las condiciones activas de Salud
 * del sistema y de seguridad, auto-resuelve las que ya no aplican y (opcional)
 * poda el historial resuelto.
 *
 * Producción: programar cada minuto en el scheduler. En desarrollo sin
 * scheduler, el endpoint del centro también dispara una sincronización
 * throttled al listar, así que las alertas nunca quedan totalmente obsoletas.
 */
class SyncAdminAlerts extends Command
{
    protected $signature = 'charbook:alerts-sync {--prune : Poda además el historial resuelto antiguo}';

    protected $description = 'Sincroniza el centro de alertas administrativas (salud + seguridad) y opcionalmente poda el historial';

    public function handle(HealthCheckService $health, AlertCenter $center): int
    {
        try {
            $summary = $health->summary();
            $center->syncFromHealth($summary['alerts'] ?? []);
        } catch (\Throwable $e) {
            $this->error('No se pudo sincronizar desde Salud del sistema: ' . $e->getMessage());
        }

        try {
            $center->syncSecurity();
        } catch (\Throwable $e) {
            $this->error('No se pudo sincronizar seguridad: ' . $e->getMessage());
        }

        if ($this->option('prune')) {
            $pruned = $center->prune();
            $this->info("Historial podado: {$pruned} alerta(s) resuelta(s) antigua(s) eliminada(s).");
        }

        $this->info('Centro de alertas sincronizado.');

        return self::SUCCESS;
    }
}
