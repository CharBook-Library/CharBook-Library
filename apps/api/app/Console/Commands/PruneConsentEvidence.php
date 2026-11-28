<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneConsentEvidence extends Command
{
    protected $signature = 'charbook:prune-consent-evidence {--dry-run : Solo cuenta lo que se borraría.}';

    protected $description = 'Borra la evidencia técnica vencida de los consentimientos (IP y navegador). El registro y su huella se conservan.';

    public function handle(): int
    {
        $guestCutoff = CarbonImmutable::now('UTC')->subDays((int) config('legal.retention.guest_evidence_days', 730))->format('Y-m-d H:i:s.uP');
        $formerCutoff = CarbonImmutable::now('UTC')->subDays((int) config('legal.retention.former_user_evidence_days', 1825))->format('Y-m-d H:i:s.uP');

        $guest = DB::table('consent_evidence')
            ->whereIn('consent_record_id', DB::table('consent_records')
                ->select('id')
                ->whereNull('user_id')
                ->where('occurred_at', '<', $guestCutoff));

        $former = DB::table('consent_evidence')
            ->whereIn('consent_record_id', DB::table('consent_records')
                ->select('id')
                ->whereNotNull('user_id')
                ->where('occurred_at', '<', $formerCutoff)
                ->whereNotIn('user_id', DB::table('users')->select('id')));

        if ($this->option('dry-run')) {
            $this->info('Visitantes: '.$guest->count().' · Cuentas eliminadas: '.$former->count().' (sin borrar).');

            return self::SUCCESS;
        }

        $deletedGuest = $guest->delete();
        $deletedFormer = $former->delete();

        $this->info("Evidencia borrada. Visitantes: {$deletedGuest} · Cuentas eliminadas: {$deletedFormer}.");

        return self::SUCCESS;
    }
}
