<?php

use Illuminate\Foundation\Inspiring;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Cada schedule:run real deja una senal para detectar cron/timer detenidos.
Schedule::call(function (): void {
    Cache::put(AppServiceProvider::SCHEDULER_HEARTBEAT_KEY, now()->timestamp, 3600);
})->name('charbook:scheduler-heartbeat')->everyMinute()->withoutOverlapping();

Schedule::command('downloads:prune')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// ===== Limpieza automática del centro de notificaciones =====
// Cada noche a las 3:00 AM borra:
//   - notificaciones LEÍDAS de más de 30 días
//   - notificaciones SIN LEER de más de 60 días
Schedule::command('notifications:purge')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('charbook:prune-reward-movements')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->runInBackground();

// ===== Salud del sistema =====
// Análisis diario de integridad de archivos (EPUB/PDF/portadas). El panel
// de salud muestra el resultado del último análisis con su fecha.
Schedule::command('charbook:scan-files')
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('charbook:mirror-covers --limit=100')
    ->hourlyAt(25)
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('charbook:prepare-readings --limit=20')
    ->hourlyAt(40)
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('charbook:import-classic-comics')
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->runInBackground();

// ===== Higiene de tokens de sesión =====
// Los tokens Sanctum expirados se RECHAZAN al usarse, pero nunca se borran
// solos: sin esto, personal_access_tokens crece indefinidamente. Poda semanal
// de los que llevan >24 h vencidos (margen para depuración post-incidente).
Schedule::command('sanctum:prune-expired --hours=24')
    ->weekly()
    ->withoutOverlapping()
    ->runInBackground();

// ===== Centro de alertas administrativas =====
// Cada minuto: registra condiciones activas de salud/seguridad, auto-resuelve
// las que ya no aplican y deja historial. La poda del historial resuelto va
// una vez al día.
Schedule::command('charbook:alerts-sync')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('charbook:alerts-sync --prune')
    ->dailyAt('04:15')
    ->withoutOverlapping()
    ->runInBackground();

// ===== Backups cifrados =====
// Desactivados por defecto. En produccion requieren BACKUP_ENABLED y
// BACKUP_SCHEDULE_ENABLED, PostgreSQL, bucket privado y clave dedicada.
Schedule::command('charbook:backup --execute --scheduled')
    ->dailyAt((string) config('backup.daily_at', '03:30'))
    ->when(fn () => (bool) config('backup.schedule_enabled'))
    ->withoutOverlapping(360)
    ->onOneServer()
    ->runInBackground();

Schedule::command('charbook:backup-prune --execute --scheduled')
    ->dailyAt((string) config('backup.prune_at', '04:30'))
    ->when(fn () => (bool) config('backup.schedule_enabled'))
    ->withoutOverlapping(120)
    ->onOneServer()
    ->runInBackground();

// ===== Monetización =====
// Libera Creator Coins cuya retención antifraude venció (pending → available)
Schedule::command('charbook:release-creator-holds')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Creator Fund del mes anterior, el día 8 de cada mes a las 4:00
Schedule::command('charbook:creator-fund ' . now()->subMonthNoOverflow()->format('Y-m'))
    ->monthlyOn(8, '04:00')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('charbook:prune-consent-evidence')
    ->monthlyOn(1, '03:45')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('charbook:sync-identity-verifications')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('charbook:creator-payouts')
    ->dailyAt('10:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

Schedule::command('charbook:subscription-renewal-reminders')
    ->dailyAt('15:00')
    ->withoutOverlapping()
    ->onOneServer();
