<?php

namespace App\Console\Commands;

use App\Services\Catalog\ClassicsImporter;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ImportClassics extends Command
{
    protected $signature = 'charbook:import-classics
        {--file= : Ruta de otro catálogo JSON}
        {--only=* : Solo estas claves (gutenberg:ID) o IDs de Gutenberg}
        {--format= : Solo las obras de un formato (epub, pdf o serie)}
        {--limit=0 : Máximo de obras a procesar}
        {--skip-files : No generar PDF ni capítulos (quedan pendientes)}
        {--dry-run : Solo mostrar lo que se importaría}';

    protected $description = 'Importa o actualiza el catálogo de clásicos de dominio público (EPUB, PDF y novelas por capítulos).';

    public function handle(ClassicsImporter $importer): int
    {
        @ini_set('memory_limit', '1024M');

        try {
            $entries = $importer->manifest($this->option('file') ?: null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $only = collect((array) $this->option('only'))
            ->map(fn ($v) => str_starts_with((string) $v, 'gutenberg:') ? (string) $v : 'gutenberg:'.$v)
            ->all();
        if ($only !== []) {
            $entries = array_values(array_filter($entries, fn ($e) => in_array($e['key'], $only, true)));
        }
        if ($format = $this->option('format')) {
            $entries = array_values(array_filter($entries, fn ($e) => $e['format'] === $format));
        }
        if (($limit = (int) $this->option('limit')) > 0) {
            $entries = array_slice($entries, 0, $limit);
        }

        if ($this->option('dry-run')) {
            foreach ($entries as $entry) {
                $this->line("{$entry['key']} · {$entry['format']} · {$entry['title']}");
            }
            $this->info('[DRY-RUN] '.count($entries).' obras en el catálogo.');

            return self::SUCCESS;
        }

        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($entries as $entry) {
            try {
                $result = $importer->import($entry, ! $this->option('skip-files'));
                $counts[$result['status']]++;
                $mark = $result['status'] === 'skipped' ? '·' : '✓';
                $this->line("{$mark} {$entry['title']} — {$result['message']}");
            } catch (\Throwable $e) {
                report($e);
                $counts['failed']++;
                $this->warn("✗ {$entry['title']} — {$e->getMessage()}");
            }
        }

        $this->info("Nuevas: {$counts['created']}. Actualizadas: {$counts['updated']}. Omitidas: {$counts['skipped']}. Con error: {$counts['failed']}.");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
