<?php

namespace App\Services\Identity;

use App\Contracts\IdentityProvider;
use App\Models\CreatorIdentityVerification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class IdentityProviders
{
    public const RETRY_MINUTES = 60;

    private array $providers = [];

    private array $order = [];

    public function __construct(iterable $providers, ?array $order = null)
    {
        foreach ($providers as $provider) {
            $this->providers[$provider->name()] ??= $provider;
        }

        foreach ($order ?? array_keys($this->providers) as $name) {
            if (is_string($name) && isset($this->providers[$name]) && ! in_array($name, $this->order, true)) {
                $this->order[] = $name;
            }
        }
    }

    public function get(?string $name): ?IdentityProvider
    {
        return $name !== null ? ($this->providers[$name] ?? null) : null;
    }

    public function anyConfigured(): bool
    {
        foreach ($this->order as $name) {
            if ($this->providers[$name]->configured()) {
                return true;
            }
        }

        return false;
    }

    public function pick(array $skip = []): ?IdentityProvider
    {
        foreach ($this->order as $name) {
            $provider = $this->providers[$name];
            if (! in_array($name, $skip, true) && $provider->configured() && ! $this->exhausted($provider)) {
                return $provider;
            }
        }

        return null;
    }

    public function exhausted(IdentityProvider $provider): bool
    {
        return Cache::has($this->flagKey($provider->name()))
            || $this->used($provider->name()) >= max(0, $provider->monthlyCap());
    }

    public function used(string $name): int
    {
        [$from, $to] = self::month();

        return CreatorIdentityVerification::where('provider', $name)
            ->whereIn('status', [
                CreatorIdentityVerification::STATUS_PENDING,
                CreatorIdentityVerification::STATUS_APPROVED,
                CreatorIdentityVerification::STATUS_REJECTED,
            ])
            ->whereBetween('created_at', [$from, $to])
            ->count();
    }

    public function markExhausted(string $name): void
    {
        Cache::put($this->flagKey($name), true, now()->addMinutes(self::RETRY_MINUTES));
    }

    public function summary(): array
    {
        $rows = [];
        foreach (array_merge($this->order, array_values(array_diff(array_keys($this->providers), $this->order))) as $name) {
            $provider = $this->providers[$name];
            $configured = $provider->configured();
            $rows[] = [
                'name' => $name,
                'label' => $provider->label(),
                'configured' => $configured,
                'used' => $this->used($name),
                'cap' => max(0, $provider->monthlyCap()),
                'available' => in_array($name, $this->order, true) && $configured && ! $this->exhausted($provider),
            ];
        }

        return $rows;
    }

    public static function month(): array
    {
        $now = CarbonImmutable::now('UTC');

        return [$now->startOfMonth(), $now->endOfMonth()];
    }

    private function flagKey(string $name): string
    {
        return 'identity:provider-unavailable:'.$name;
    }
}
