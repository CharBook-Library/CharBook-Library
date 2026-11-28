<?php

namespace App\Console\Commands;

use App\Services\Catalog\ClassicComicsImporter;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ImportClassicComics extends Command
{
    protected $signature = 'charbook:import-classic-comics
        {--file= : Ruta de otro catálogo JSON}
        {--only=* : Solo estas claves (commons:...)}
        {--dry-run : Solo mostrar lo que se importaría}';

    protected $description = 'Importa historietas clásicas de dominio público desde Wikimedia Commons.';

    public function handle(ClassicComicsImporter $importer): int
    {
        try {
            $entries = $importer->manifest($this->option('file') ?: null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $only = (array) $this->option('only');
        if ($only !== []) {
            $entries = array_values(array_filter($entries, fn ($e) => in_array($e['key'], $only, true)));
        }

        if ($this->option('dry-run')) {
            foreach ($entries as $entry) {
                $this->line("{$entry['key']} · {$entry['title']}");
            }
            $this->info('[DRY-RUN] '.count($entries).' historietas en el catálogo.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($entries as $entry) {
            try {
                $result = $importer->import($entry);
                $this->line(($result['status'] === 'skipped' ? '· ' : '✓ ')."{$entry['title']} — {$result['message']}");
            } catch (\Throwable $e) {
                report($e);
                $failed++;
                $this->warn("✗ {$entry['title']} — {$e->getMessage()}");
            }
        }

        $this->info('Historietas procesadas: '.count($entries).'. Con error: '.$failed.'.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
