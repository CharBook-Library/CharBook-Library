<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\Reading\BookReadingText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class PrepareBookReadings extends Command
{
    private const RETRY_AFTER_HOURS = 12;

    protected $signature = 'charbook:prepare-readings
                            {--limit=20 : Máximo de obras que se preparan en esta pasada}
                            {--retry-failed : Reintenta también las que fallaron hace poco}
                            {--dry-run : Solo lista las obras que prepararía}';

    protected $description = 'Prepara el texto de lectura de las obras EPUB publicadas para que la app las abra al instante y no dependa del sitio de origen.';

    public function handle(BookReadingText $texts): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('La opción --limit debe ser un entero entre 1 y 1000.');

            return self::INVALID;
        }

        $retryFailed = (bool) $this->option('retry-failed');
        $pending = collect();

        Book::query()
            ->publiclyVisible()
            ->whereIn('file_type', ['epub', 'both'])
            ->where(fn ($q) => $q->whereNotNull('file_path')->orWhereNotNull('file_url'))
            ->orderBy('id')
            ->chunk(100, function ($books) use ($texts, $retryFailed, $limit, $pending) {
                foreach ($books as $book) {
                    if (! BookReadingText::supports($book) || $texts->isPrepared($book)) {
                        continue;
                    }
                    if (! $retryFailed && Cache::has($this->failureKey($book))) {
                        continue;
                    }
                    $pending->push($book);
                    if ($pending->count() >= $limit) {
                        return false;
                    }
                }

                return true;
            });

        if ($pending->isEmpty()) {
            $this->info('No hay lecturas pendientes de preparar.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            foreach ($pending as $book) {
                $this->line("#{$book->id} {$book->title}");
            }
            $this->info("[DRY-RUN] Prepararía {$pending->count()} lecturas.");

            return self::SUCCESS;
        }

        $prepared = 0;
        $failed = 0;
        foreach ($pending as $book) {
            try {
                $parts = count($texts->sections($book));
                $prepared++;
                Cache::forget($this->failureKey($book));
                $this->line("✓ #{$book->id} {$book->title} ({$parts} partes)");
            } catch (\RuntimeException $e) {
                $failed++;
                Cache::put($this->failureKey($book), true, now()->addHours(self::RETRY_AFTER_HOURS));
                $this->warn("✗ #{$book->id} {$book->title}: {$e->getMessage()}");
            }
        }

        $this->info("Lecturas preparadas: {$prepared}. Sin preparar: {$failed}.");

        return self::SUCCESS;
    }

    private function failureKey(Book $book): string
    {
        return 'reading-prepare:failed:'.$book->id.':'.sha1((string) $book->file_path.'|'.$book->file_url);
    }
}
