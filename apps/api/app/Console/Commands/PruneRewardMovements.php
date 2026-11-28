<?php

namespace App\Console\Commands;

use App\Models\CoinTransaction;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PruneRewardMovements extends Command
{
    public const PRUNABLE_TYPES = ['daily_login', 'ad_reward'];

    public const ROLLUP_TYPE = 'reward_rollup';

    public const MIN_DAYS = 8;

    protected $signature = 'charbook:prune-reward-movements
                            {--days=30 : Días que se conservan los movimientos de login diario y anuncios}
                            {--dry-run : Solo cuenta cuántos movimientos compactaría}';

    protected $description = 'Junta en una sola línea por usuario los movimientos Reward antiguos de login diario y anuncios, y borra los individuales.';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => self::MIN_DAYS]]);
        if ($days === false) {
            $this->error('La opción --days debe ser un entero mayor o igual a '.self::MIN_DAYS.'.');

            return self::INVALID;
        }

        $cutoff = now()->subDays($days);

        if ($this->option('dry-run')) {
            $count = $this->prunable($cutoff)->count();
            $this->info("[DRY-RUN] Compactaría {$count} movimientos de más de {$days} días.");

            return self::SUCCESS;
        }

        $removed = 0;
        $users = 0;

        $this->prunable($cutoff)
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->each(function ($userId) use ($cutoff, &$removed, &$users) {
                $removed += $this->compactUser((int) $userId, $cutoff);
                $users++;
            });

        $this->info("Movimientos compactados: {$removed} de {$users} usuarios.");

        return self::SUCCESS;
    }

    private function prunable(Carbon $cutoff): Builder
    {
        return CoinTransaction::query()
            ->whereIn('type', self::PRUNABLE_TYPES)
            ->where('currency', 'reward')
            ->where('amount', '>', 0)
            ->where('created_at', '<', $cutoff);
    }

    private function compactUser(int $userId, Carbon $cutoff): int
    {
        return DB::transaction(function () use ($userId, $cutoff) {
            $lastId = $this->prunable($cutoff)->where('user_id', $userId)->max('id');
            if ($lastId === null) {
                return 0;
            }

            $rows = $this->prunable($cutoff)->where('user_id', $userId)->where('id', '<=', $lastId);
            $sum = (int) (clone $rows)->sum('amount');
            $count = (clone $rows)->count();
            $last = CoinTransaction::findOrFail($lastId);

            $key = self::ROLLUP_TYPE.':'.$userId;
            $rollup = CoinTransaction::where('idempotency_key', $key)->lockForUpdate()->first();

            $attributes = [
                'amount' => (int) ($rollup?->amount ?? 0) + $sum,
                'balance_after' => $last->balance_after,
                'meta' => [
                    'movements' => (int) ($rollup?->meta['movements'] ?? 0) + $count,
                    'until' => $last->created_at->toIso8601String(),
                ],
                'created_at' => $last->created_at,
            ];

            if ($rollup) {
                $rollup->forceFill($attributes)->save();
            } else {
                CoinTransaction::create($attributes + [
                    'user_id' => $userId,
                    'currency' => 'reward',
                    'type' => self::ROLLUP_TYPE,
                    'idempotency_key' => $key,
                ]);
            }

            return $rows->delete();
        });
    }
}
