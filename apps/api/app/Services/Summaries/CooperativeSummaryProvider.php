<?php

namespace App\Services\Summaries;

use App\Contracts\SummaryProvider;
use App\Models\Book;
use Illuminate\Support\Facades\Cache;

class CooperativeSummaryProvider implements SummaryProvider
{
    public const SCOPE_CATALOG = 'catalog';

    public const SCOPE_ALL = 'all';

    private const FAILURES_TO_OPEN = 3;

    private const CONFIG_COOLDOWN_SECONDS = 1800;

    public function __construct(
        private readonly ?SummaryProvider $free,
        private readonly ?SummaryProvider $paid,
        private readonly string $freeScope = self::SCOPE_CATALOG,
        private readonly int $paidDailyTokens = 0,
        private readonly int $cooldownSeconds = 600,
        private readonly bool $freeAllowed = false,
    ) {}

    public function name(): string
    {
        return 'cooperative';
    }

    public function forBook(Book $book): self
    {
        return new self(
            free: $this->free,
            paid: $this->paid,
            freeScope: $this->freeScope,
            paidDailyTokens: $this->paidDailyTokens,
            cooldownSeconds: $this->cooldownSeconds,
            freeAllowed: $this->freeScope === self::SCOPE_ALL || self::isPublicCatalog($book),
        );
    }

    public static function isPublicCatalog(Book $book): bool
    {
        return $book->creator_id === null && ! $book->is_original && $book->access_type === 'free';
    }

    public function summarize(string $instructions, string $content): SummaryResult
    {
        $useFree = $this->free !== null && ($this->freeAllowed || $this->freeScope === self::SCOPE_ALL);
        $candidates = array_values(array_filter([$useFree ? $this->free : null, $this->paid]));
        if ($candidates === []) {
            throw new SummaryException('Los resúmenes con IA no están disponibles para esta obra por ahora.');
        }

        $last = null;
        $budgetReached = false;
        foreach ($candidates as $provider) {
            if ($this->isOpen($provider)) {
                continue;
            }
            if ($provider === $this->paid && $this->paidBudgetExhausted()) {
                $budgetReached = true;

                continue;
            }

            try {
                $result = $provider->summarize($instructions, $content);
            } catch (SummaryException $e) {
                $this->recordFailure($provider, $e);
                $last = $e;

                continue;
            }

            Cache::forget($this->key('failures', $provider));
            if ($provider === $this->paid && $this->paidDailyTokens > 0) {
                $this->addPaidTokens($result->inputTokens + $result->outputTokens);
            }

            return $result;
        }

        if ($budgetReached && ($last === null || ! $last->transient)) {
            throw new SummaryException('Se alcanzó el límite diario de resúmenes con IA. Inténtalo de nuevo mañana.');
        }

        throw $last ?? new SummaryException('El servicio de resúmenes está ocupado. Inténtalo de nuevo en unos minutos.', transient: true);
    }

    private function recordFailure(SummaryProvider $provider, SummaryException $e): void
    {
        if (! $e->providerFault) {
            return;
        }

        if (! $e->transient) {
            Cache::put($this->key('open', $provider), true, self::CONFIG_COOLDOWN_SECONDS);

            return;
        }

        $failures = $this->increment($this->key('failures', $provider), $this->cooldownSeconds);
        if ($e->rateLimited || $failures >= self::FAILURES_TO_OPEN) {
            Cache::put($this->key('open', $provider), true, $this->cooldownSeconds);
            Cache::forget($this->key('failures', $provider));
        }
    }

    private function isOpen(SummaryProvider $provider): bool
    {
        return (bool) Cache::get($this->key('open', $provider), false);
    }

    private function paidBudgetExhausted(): bool
    {
        return $this->paidDailyTokens > 0
            && (int) Cache::get($this->budgetKey(), 0) >= $this->paidDailyTokens;
    }

    private function addPaidTokens(int $tokens): void
    {
        if ($tokens <= 0) {
            return;
        }

        Cache::add($this->budgetKey(), 0, now()->addDay()->startOfDay());
        Cache::increment($this->budgetKey(), $tokens);
    }

    private function increment(string $key, int $ttl): int
    {
        Cache::add($key, 0, $ttl);

        return (int) Cache::increment($key);
    }

    private function budgetKey(): string
    {
        return 'ai-summaries:paid-tokens:'.now()->toDateString();
    }

    private function key(string $kind, SummaryProvider $provider): string
    {
        return 'ai-summaries:'.$kind.':'.$provider->name();
    }
}
