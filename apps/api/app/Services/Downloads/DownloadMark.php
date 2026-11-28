<?php

namespace App\Services\Downloads;

use App\Models\User;
use App\Models\WorkDownload;
use Carbon\CarbonInterface;

final class DownloadMark
{
    public function __construct(
        public readonly string $holder,
        public readonly string $date,
        public readonly string $code,
    ) {}

    public static function for(User $user, WorkDownload $download): self
    {
        return new self(self::handleOf($user), now()->format('d/m/Y'), $download->displayCode());
    }

    public static function offline(User $user, string $code, CarbonInterface $date): self
    {
        return new self(self::handleOf($user), $date->format('d/m/Y'), $code);
    }

    public function line(): string
    {
        return "Copia personal de {$this->holder} · {$this->date} · Código {$this->code}";
    }

    private static function handleOf(User $user): string
    {
        $handle = preg_replace('/[^\pL\pN_.-]+/u', '', (string) $user->username) ?: 'lector';

        return '@'.mb_substr($handle, 0, 40);
    }
}
