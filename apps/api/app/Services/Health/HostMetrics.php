<?php

namespace App\Services\Health;

/**
 * CPU y memoria del HOST donde corre PHP.
 *
 * Multiplataforma con degradación elegante:
 *  - CPU: load average vía sys_getloadavg() (Linux/macOS). En Windows no existe
 *    → se reporta null con available=false, nunca rompe el panel.
 *  - Memoria: en Linux se lee /proc/meminfo (memoria real del host). En otros
 *    SO se reporta la memoria del proceso PHP como aproximación, marcada como tal.
 *
 * Pensado para producción Linux; en el Windows de desarrollo degrada a "no
 * disponible" sin lanzar excepciones.
 */
class HostMetrics
{
    public function snapshot(): array
    {
        return [
            'cpu' => $this->cpu(),
            'memory' => $this->memory(),
        ];
    }

    private function cpu(): array
    {
        $cores = $this->cpuCores();

        if (! function_exists('sys_getloadavg')) {
            return ['available' => false, 'cores' => $cores, 'load_1m' => null, 'load_per_core_pct' => null, 'status' => 'ok'];
        }

        try {
            $load = sys_getloadavg();
        } catch (\Throwable) {
            $load = false;
        }
        if (! is_array($load) || ! isset($load[0])) {
            return ['available' => false, 'cores' => $cores, 'load_1m' => null, 'load_per_core_pct' => null, 'status' => 'ok'];
        }

        $load1 = round((float) $load[0], 2);
        // load / núcleos ≈ saturación (100% = un núcleo por proceso listo de media).
        $perCore = $cores > 0 ? round($load1 / $cores * 100, 1) : null;
        $warn = (float) config('health.host.cpu_warning_pct', 85);
        $crit = (float) config('health.host.cpu_critical_pct', 100);

        return [
            'available' => true,
            'cores' => $cores,
            'load_1m' => $load1,
            'load_5m' => isset($load[1]) ? round((float) $load[1], 2) : null,
            'load_15m' => isset($load[2]) ? round((float) $load[2], 2) : null,
            'load_per_core_pct' => $perCore,
            'status' => $perCore === null ? 'ok'
                : ($perCore >= $crit ? 'critical' : ($perCore >= $warn ? 'warning' : 'ok')),
        ];
    }

    private function memory(): array
    {
        $warn = (float) config('health.host.memory_warning_pct', 85);
        $crit = (float) config('health.host.memory_critical_pct', 92);

        // Linux: memoria REAL del host desde /proc/meminfo.
        if (is_readable('/proc/meminfo')) {
            try {
                $raw = (string) @file_get_contents('/proc/meminfo');
                $total = $this->meminfoValue($raw, 'MemTotal');
                $available = $this->meminfoValue($raw, 'MemAvailable');
                if ($total > 0 && $available !== null) {
                    $usedPct = round((1 - $available / $total) * 100, 1);
                    return [
                        'available' => true,
                        'scope' => 'host',
                        'total_mb' => (int) round($total / 1024),
                        'available_mb' => (int) round($available / 1024),
                        'used_pct' => $usedPct,
                        'status' => $usedPct >= $crit ? 'critical' : ($usedPct >= $warn ? 'warning' : 'ok'),
                    ];
                }
            } catch (\Throwable) {
                // cae al fallback de proceso
            }
        }

        // Fallback (Windows/otros): memoria del PROCESO PHP, marcada como tal.
        return [
            'available' => true,
            'scope' => 'process',
            'total_mb' => null,
            'available_mb' => null,
            'process_usage_mb' => round(memory_get_usage(true) / 1048576, 1),
            'process_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'used_pct' => null,
            'status' => 'ok',
        ];
    }

    private function meminfoValue(string $raw, string $key): ?int
    {
        if (preg_match('/^' . preg_quote($key, '/') . ':\s+(\d+)\s*kB/m', $raw, $m)) {
            return (int) $m[1]; // kB
        }

        return null;
    }

    private function cpuCores(): int
    {
        // nproc real en Linux; en Windows NUMBER_OF_PROCESSORS; si no, 1.
        $env = getenv('NUMBER_OF_PROCESSORS');
        if ($env !== false && (int) $env > 0) {
            return (int) $env;
        }
        if (is_readable('/proc/cpuinfo')) {
            $count = @substr_count((string) @file_get_contents('/proc/cpuinfo'), 'processor');
            if ($count > 0) {
                return $count;
            }
        }

        return 1;
    }
}
