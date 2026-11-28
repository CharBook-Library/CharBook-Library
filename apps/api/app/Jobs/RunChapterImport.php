<?php

namespace App\Jobs;

use App\Models\Chapter;
use App\Models\ChapterImport;
use App\Services\MediaStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Crea los capítulos reales a partir del contenido ya parseado.
 *
 * La base de datos decide qué ejecución procesa el import y conserva una
 * identidad estable por posición de origen para que un retry no duplique datos.
 */
class RunChapterImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    private const CHUNK = 25;

    private ?string $processingToken = null;

    public function __construct(public int $importId)
    {
        $this->processingToken = (string) Str::uuid();
    }

    public function handle(MediaStorage $mediaStorage): void
    {
        $token = $this->processingToken ??= (string) Str::uuid();
        if (! $this->claim($token)) {
            return;
        }

        $import = ChapterImport::with('book')->find($this->importId);
        if (! $import) {
            return;
        }

        if (! $import->book) {
            $this->markFailed($import, $token, 'La obra ya no existe.');

            return;
        }

        $full = $this->loadParsed($import, $mediaStorage);
        if ($full === null) {
            $this->markFailed($import, $token, 'No se encontró el contenido analizado.');

            return;
        }

        try {
            $this->createChapters($import, array_values($full), $token, $mediaStorage);
        } catch (Throwable $e) {
            report($e);
            $this->markFailed($import, $token, 'Ocurrió un error durante la importación.');

            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        if ($this->processingToken === null) {
            return;
        }

        $import = ChapterImport::query()->find($this->importId);
        if ($import) {
            $this->markFailed(
                $import,
                $this->processingToken,
                'Error inesperado durante la importación.',
            );
        }
    }

    private function claim(string $token): bool
    {
        return ChapterImport::query()
            ->whereKey($this->importId)
            ->where('status', ChapterImport::STATUS_IMPORTING)
            ->whereNull('processing_token')
            ->update([
                'processing_token' => $token,
                'started_at' => now(),
            ]) === 1;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function createChapters(ChapterImport $import, array $items, string $token, MediaStorage $mediaStorage): void
    {
        $book = $import->book;
        if (! $book) {
            throw new RuntimeException('The chapter import has no book.');
        }

        $total = count($items);
        $existing = Chapter::withTrashed()
            ->where('chapter_import_id', $import->id)
            ->orderBy('import_position')
            ->get(['id', 'book_id', 'number', 'position', 'import_position']);

        [$baseNumber, $basePosition] = $this->resolveOffsets($import, $existing);
        $persistedPositions = $existing
            ->pluck('import_position')
            ->mapWithKeys(fn ($position): array => [(int) $position => true])
            ->all();
        $persistedCount = $this->persistedChapterCount($import->id);

        if (! $this->updateClaimed($import, $token, [
            'total' => $total,
            'progress' => min($persistedCount, $total),
            'created_count' => $persistedCount,
            'error' => null,
        ])) {
            throw new RuntimeException('The chapter import claim was lost.');
        }

        $publish = (bool) ($import->options['publish'] ?? false);
        foreach (array_chunk($items, self::CHUNK, true) as $chunk) {
            foreach ($chunk as $sourceIndex => $item) {
                $sourcePosition = $sourceIndex + 1;
                if (isset($persistedPositions[$sourcePosition])) {
                    continue;
                }

                $hasBody = trim((string) ($item['body'] ?? '')) !== '';
                $chapter = new Chapter([
                    'title' => $item['title'],
                    'body' => $item['body'],
                    'number' => $baseNumber + $sourcePosition,
                    'position' => $basePosition + $sourcePosition,
                    'is_published' => $publish && $hasBody,
                ]);
                $chapter->chapter_import_id = $import->id;
                $chapter->import_position = $sourcePosition;
                $book->chapters()->save($chapter);
                $persistedPositions[$sourcePosition] = true;
            }

            $created = $this->persistedChapterCount($import->id);
            if (! $this->updateClaimed($import, $token, [
                'progress' => min($created, $total),
                'created_count' => $created,
            ])) {
                throw new RuntimeException('The chapter import claim was lost.');
            }
        }

        $positions = Chapter::withTrashed()
            ->where('chapter_import_id', $import->id)
            ->orderBy('import_position')
            ->pluck('import_position')
            ->map(fn ($position): int => (int) $position)
            ->all();
        $expectedPositions = $total === 0 ? [] : range(1, $total);
        $persistedCount = $this->persistedChapterCount($import->id);

        if ($persistedCount !== $total || $positions !== $expectedPositions) {
            $this->markFailed($import, $token, 'El resultado persistido de la importación es inconsistente.');

            return;
        }

        $wordCount = 0;
        $warningCount = 0;
        foreach ($items as $item) {
            $wordCount += (int) ($item['word_count'] ?? 0);
            $warningCount += empty($item['warning']) ? 0 : 1;
        }

        $finished = ChapterImport::query()
            ->whereKey($import->id)
            ->where('status', ChapterImport::STATUS_IMPORTING)
            ->where('processing_token', $token)
            ->update([
                'status' => ChapterImport::STATUS_DONE,
                'processing_token' => null,
                'progress' => $total,
                'created_count' => $persistedCount,
                'word_count' => $wordCount,
                'warning_count' => $warningCount,
                'error_count' => 0,
                'error' => null,
                'finished_at' => now(),
            ]);

        if ($finished === 1) {
            $this->cleanup($import, $mediaStorage);
        }
    }

    /**
     * @param  Collection<int, Chapter>  $existing
     * @return array{int, int}
     */
    private function resolveOffsets(ChapterImport $import, $existing): array
    {
        $anchor = $existing->first();
        if (! $anchor) {
            return [
                (int) ($import->book?->chapters()->max('number') ?? 0),
                (int) ($import->book?->chapters()->max('position') ?? 0),
            ];
        }

        $baseNumber = (int) $anchor->number - (int) $anchor->import_position;
        $basePosition = (int) $anchor->position - (int) $anchor->import_position;

        foreach ($existing as $chapter) {
            if ((int) $chapter->book_id !== (int) $import->book_id
                || (int) $chapter->number - (int) $chapter->import_position !== $baseNumber
                || (int) $chapter->position - (int) $chapter->import_position !== $basePosition) {
                throw new RuntimeException('The persisted chapter import positions are inconsistent.');
            }
        }

        return [$baseNumber, $basePosition];
    }

    private function persistedChapterCount(int $importId): int
    {
        return Chapter::withTrashed()->where('chapter_import_id', $importId)->count();
    }

    private function updateClaimed(ChapterImport $import, string $token, array $values): bool
    {
        return ChapterImport::query()
            ->whereKey($import->id)
            ->where('status', ChapterImport::STATUS_IMPORTING)
            ->where('processing_token', $token)
            ->update($values) === 1;
    }

    private function loadParsed(ChapterImport $import, MediaStorage $mediaStorage): ?array
    {
        if (! $import->parsed_path) {
            return null;
        }

        $contents = $mediaStorage->temporaryContents($import->parsed_path);
        if (! is_string($contents)) {
            return null;
        }
        $data = json_decode($contents, true);

        return is_array($data) ? $data : null;
    }

    private function markFailed(ChapterImport $import, string $token, string $message): void
    {
        $created = $this->persistedChapterCount($import->id);

        ChapterImport::query()
            ->whereKey($import->id)
            ->where('status', ChapterImport::STATUS_IMPORTING)
            ->where('processing_token', $token)
            ->update([
                'status' => ChapterImport::STATUS_FAILED,
                'processing_token' => null,
                'progress' => $created,
                'created_count' => $created,
                'error_count' => 1,
                'error' => $message,
                'finished_at' => now(),
            ]);
    }

    private function cleanup(ChapterImport $import, MediaStorage $mediaStorage): void
    {
        foreach ([$import->source_path, $import->parsed_path] as $path) {
            if ($path) {
                $mediaStorage->deleteTemporary($path);
            }
        }
    }
}
