<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\Covers\CoverMirror;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class MirrorBookCovers extends Command
{
    private const RETRY_AFTER_HOURS = 12;

    protected $signature = 'charbook:mirror-covers
                            {--limit=100 : Máximo de portadas que se copian en esta pasada}
                            {--retry-failed : Reintenta también las que fallaron hace poco}
                            {--dry-run : Solo lista las portadas que copiaría}';

    protected $description = 'Guarda una copia propia de las portadas externas (Gutenberg, Open Library, Google Books) para que la web y la app no dependan de esos sitios.';

    public function handle(CoverMirror $mirror): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        if ($limit === false) {
            $this->error('La opción --limit debe ser un entero entre 1 y 5000.');

            return self::INVALID;
        }

        $retryFailed = (bool) $this->option('retry-failed');
        $pending = Book::query()
            ->whereNotNull('cover_url')
            ->where('cover_url', 'like', 'http%')
            ->orderBy('id')
            ->get(['id', 'title', 'cover_url', 'cover_path'])
            ->filter(fn (Book $book) => $mirror->needsMirror($book)
                && ($retryFailed || ! Cache::has($this->failureKey($book))))
            ->take($limit);

        if ($pending->isEmpty()) {
            $this->info('No hay portadas externas pendientes de copiar.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            foreach ($pending as $book) {
                $this->line("#{$book->id} {$book->title} ← {$book->cover_url}");
            }
            $this->info("[DRY-RUN] Copiaría {$pending->count()} portadas.");

            return self::SUCCESS;
        }

        $copied = 0;
        $failed = 0;
        foreach ($pending as $book) {
            try {
                $path = $mirror->mirror($book);
                $copied++;
                Cache::forget($this->failureKey($book));
                $this->line("✓ #{$book->id} {$book->title} → {$path}");
            } catch (\RuntimeException $e) {
                $failed++;
                Cache::put($this->failureKey($book), true, now()->addHours(self::RETRY_AFTER_HOURS));
                $this->warn("✗ #{$book->id} {$book->title}: {$e->getMessage()}");
            }
        }

        $this->info("Portadas copiadas: {$copied}. Sin copiar: {$failed}.");

        return self::SUCCESS;
    }

    private function failureKey(Book $book): string
    {
        return 'cover-mirror:failed:'.$book->id.':'.sha1((string) $book->cover_url);
    }
}
