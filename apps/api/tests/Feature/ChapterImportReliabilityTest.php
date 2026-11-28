<?php

namespace Tests\Feature;

use App\Jobs\RunChapterImport;
use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\ChapterImport;
use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

class ChapterImportReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_two_interleaved_run_jobs_create_each_chapter_only_once(): void
    {
        [$book, $import] = $this->makeImport();

        $secondRunStarted = false;
        $creatingEvent = 'eloquent.creating: '.Chapter::class;
        Event::listen($creatingEvent, function () use (&$secondRunStarted, $import): void {
            if ($secondRunStarted) {
                return;
            }

            $secondRunStarted = true;
            (new RunChapterImport($import->id))->handle(app(MediaStorage::class));
        });

        try {
            (new RunChapterImport($import->id))->handle(app(MediaStorage::class));
        } finally {
            Event::forget($creatingEvent);
        }

        $import->refresh();
        $this->assertTrue($secondRunStarted);
        $this->assertSame(2, Chapter::where('book_id', $book->id)->count());
        $this->assertSame([1, 2], $this->importPositions($import));
        $this->assertSame(ChapterImport::STATUS_DONE, $import->status);
        $this->assertSame(2, $import->created_count);
        $this->assertSame(2, $import->progress);
        $this->assertNull($import->getAttribute('processing_token'));
        Storage::disk('local')->assertMissing($import->source_path);
        Storage::disk('local')->assertMissing($import->parsed_path);
    }

    public function test_losing_job_is_a_no_op_and_does_not_delete_files(): void
    {
        [$book, $import] = $this->makeImport();
        ChapterImport::query()->whereKey($import->id)->update([
            'processing_token' => (string) Str::uuid(),
        ]);
        $before = $import->fresh()->getAttributes();

        (new RunChapterImport($import->id))->handle(app(MediaStorage::class));

        $this->assertSame($before, $import->fresh()->getAttributes());
        $this->assertSame(0, Chapter::where('book_id', $book->id)->count());
        Storage::disk('local')->assertExists($import->source_path);
        Storage::disk('local')->assertExists($import->parsed_path);
    }

    public function test_second_execution_after_done_is_a_no_op(): void
    {
        [$book, $import] = $this->makeImport();
        (new RunChapterImport($import->id))->handle(app(MediaStorage::class));

        $import->refresh();
        $before = $import->getAttributes();
        Storage::disk('local')->put($import->source_path, 'sentinel source');
        Storage::disk('local')->put($import->parsed_path, 'sentinel parsed');

        (new RunChapterImport($import->id))->handle(app(MediaStorage::class));

        $this->assertSame($before, $import->fresh()->getAttributes());
        $this->assertSame(2, Chapter::where('book_id', $book->id)->count());
        Storage::disk('local')->assertExists($import->source_path);
        Storage::disk('local')->assertExists($import->parsed_path);
    }

    public function test_stale_job_cannot_fail_import_claimed_by_another_execution(): void
    {
        [$book, $import] = $this->makeImport();
        $staleJob = new RunChapterImport($import->id);
        $tokenProperty = new ReflectionProperty($staleJob, 'processingToken');
        $staleToken = $tokenProperty->getValue($staleJob);
        $currentToken = $staleToken === '00000000-0000-4000-8000-000000000000'
            ? '11111111-1111-4111-8111-111111111111'
            : '00000000-0000-4000-8000-000000000000';
        ChapterImport::query()->whereKey($import->id)->update([
            'processing_token' => $currentToken,
            'progress' => 1,
        ]);
        $before = $import->fresh()->getAttributes();

        $staleJob->failed(new RuntimeException('Fallo tardío'));

        $this->assertSame($before, $import->fresh()->getAttributes());
        $this->assertSame(0, Chapter::where('book_id', $book->id)->count());
        Storage::disk('local')->assertExists($import->source_path);
        Storage::disk('local')->assertExists($import->parsed_path);
    }

    public function test_manual_chapters_are_not_overwritten_by_imported_chapters(): void
    {
        $creator = User::factory()->create();
        $book = $this->makeBook($creator);
        $manual = Chapter::create([
            'book_id' => $book->id,
            'number' => 1,
            'position' => 1,
            'title' => 'Manual',
            'body' => 'Contenido manual.',
            'is_published' => true,
        ]);
        $secondManual = Chapter::create([
            'book_id' => $book->id,
            'number' => 2,
            'position' => 2,
            'title' => 'Manual 2',
            'body' => 'Segundo contenido manual.',
            'is_published' => true,
        ]);
        $import = $this->makeImportFor($book, $creator);

        (new RunChapterImport($import->id))->handle(app(MediaStorage::class));

        $manual->refresh();
        $this->assertNull($manual->chapter_import_id);
        $this->assertNull($manual->import_position);
        $this->assertSame('Manual', $manual->title);
        $this->assertNull($secondManual->fresh()->chapter_import_id);
        $this->assertNull($secondManual->fresh()->import_position);
        $this->assertSame(
            [1, 2, 3, 4],
            Chapter::where('book_id', $book->id)
                ->orderBy('number')
                ->pluck('number')
                ->map(fn ($number): int => (int) $number)
                ->all(),
        );
        $this->assertSame([1, 2], $this->importPositions($import));
    }

    public function test_legacy_import_without_claim_or_provenance_processes_safely(): void
    {
        [$book, $import] = $this->makeImport();
        $this->assertNull($import->getAttribute('processing_token'));

        (new RunChapterImport($import->id))->handle(app(MediaStorage::class));

        $this->assertSame(2, Chapter::where('book_id', $book->id)->count());
        $this->assertSame(ChapterImport::STATUS_DONE, $import->fresh()->status);
    }

    public function test_database_rejects_duplicate_source_positions_for_an_import(): void
    {
        [$book, $import] = $this->makeImport([
            ['title' => 'Capitulo 1', 'body' => 'Contenido.', 'word_count' => 1, 'warning' => null],
        ]);
        (new RunChapterImport($import->id))->handle(app(MediaStorage::class));

        $this->assertTrue(Schema::hasColumns('chapters', ['chapter_import_id', 'import_position']));
        $this->assertTrue(Schema::hasColumn('chapter_imports', 'processing_token'));

        $this->expectException(QueryException::class);
        $duplicate = new Chapter([
            'book_id' => $book->id,
            'number' => 99,
            'position' => 99,
            'title' => 'Duplicado',
            'body' => 'No debe persistirse.',
            'is_published' => false,
        ]);
        $duplicate->chapter_import_id = $import->id;
        $duplicate->import_position = 1;
        $duplicate->save();
    }

    public function test_exception_before_completion_marks_failed_and_keeps_files(): void
    {
        [$book, $import] = $this->makeImport();
        $creatingEvent = 'eloquent.creating: '.Chapter::class;
        Event::listen($creatingEvent, fn () => throw new RuntimeException('Fallo controlado'));

        try {
            (new RunChapterImport($import->id))->handle(app(MediaStorage::class));
            $this->fail('El job debio propagar la excepcion.');
        } catch (RuntimeException $e) {
            $this->assertSame('Fallo controlado', $e->getMessage());
        } finally {
            Event::forget($creatingEvent);
        }

        $import->refresh();
        $this->assertSame(0, Chapter::where('book_id', $book->id)->count());
        $this->assertSame(ChapterImport::STATUS_FAILED, $import->status);
        $this->assertNotSame(ChapterImport::STATUS_DONE, $import->status);
        $this->assertSame(0, $import->created_count);
        $this->assertNull($import->getAttribute('processing_token'));
        Storage::disk('local')->assertExists($import->source_path);
        Storage::disk('local')->assertExists($import->parsed_path);
    }

    public function test_retry_after_partial_creation_reuses_persisted_positions(): void
    {
        [$book, $import] = $this->makeImport();
        $creations = 0;
        $creatingEvent = 'eloquent.creating: '.Chapter::class;
        Event::listen($creatingEvent, function () use (&$creations): void {
            $creations++;
            if ($creations === 2) {
                throw new RuntimeException('Fallo despues del primer capitulo');
            }
        });

        try {
            (new RunChapterImport($import->id))->handle(app(MediaStorage::class));
            $this->fail('El primer intento debio fallar.');
        } catch (RuntimeException $e) {
            $this->assertSame('Fallo despues del primer capitulo', $e->getMessage());
        } finally {
            Event::forget($creatingEvent);
        }

        $import->refresh();
        $this->assertSame(ChapterImport::STATUS_FAILED, $import->status);
        $this->assertSame(1, $import->created_count);
        $this->assertSame([1], $this->importPositions($import));
        Storage::disk('local')->assertExists($import->source_path);
        Storage::disk('local')->assertExists($import->parsed_path);

        ChapterImport::query()->whereKey($import->id)->update([
            'status' => ChapterImport::STATUS_IMPORTING,
            'processing_token' => null,
            'error' => null,
            'finished_at' => null,
        ]);
        (new RunChapterImport($import->id))->handle(app(MediaStorage::class));

        $import->refresh();
        $this->assertSame(2, Chapter::where('book_id', $book->id)->count());
        $this->assertSame([1, 2], $this->importPositions($import));
        $this->assertSame(2, Chapter::where('chapter_import_id', $import->id)->distinct()->count('import_position'));
        $this->assertSame(ChapterImport::STATUS_DONE, $import->status);
        $this->assertSame(2, $import->created_count);
        $this->assertSame(0, $import->error_count);
        Storage::disk('local')->assertMissing($import->source_path);
        Storage::disk('local')->assertMissing($import->parsed_path);
    }

    public function test_idempotency_migration_is_additive_and_reversible(): void
    {
        $migration = require database_path(
            'migrations/2026_07_22_100000_add_idempotency_to_chapter_imports.php',
        );

        $this->assertTrue(Schema::hasColumn('chapter_imports', 'processing_token'));
        $this->assertTrue(Schema::hasColumns('chapters', ['chapter_import_id', 'import_position']));

        $migration->down();

        $this->assertFalse(Schema::hasColumn('chapter_imports', 'processing_token'));
        $this->assertFalse(Schema::hasColumn('chapters', 'chapter_import_id'));
        $this->assertFalse(Schema::hasColumn('chapters', 'import_position'));

        $migration->up();

        $this->assertTrue(Schema::hasColumn('chapter_imports', 'processing_token'));
        $this->assertTrue(Schema::hasColumns('chapters', ['chapter_import_id', 'import_position']));
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $items
     * @return array{Book, ChapterImport}
     */
    private function makeImport(?array $items = null): array
    {
        $creator = User::factory()->create();
        $book = $this->makeBook($creator);

        return [$book, $this->makeImportFor($book, $creator, $items)];
    }

    private function makeBook(User $creator): Book
    {
        $author = Author::create(['name' => 'QA Author '.Str::random(8)]);

        return Book::create([
            'title' => 'Obra concurrente '.Str::random(8),
            'description' => 'Fixture',
            'author_id' => $author->id,
            'creator_id' => $creator->id,
            'access_type' => 'free',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $items
     */
    private function makeImportFor(Book $book, User $creator, ?array $items = null): ChapterImport
    {
        $items ??= [
            ['title' => 'Capitulo 1', 'body' => 'Contenido uno.', 'word_count' => 2, 'warning' => null],
            ['title' => 'Capitulo 2', 'body' => 'Contenido dos.', 'word_count' => 2, 'warning' => null],
        ];
        $key = (string) Str::uuid();
        $sourcePath = "imports/{$key}/source.txt";
        $parsedPath = "imports/{$key}/chapters.json";
        Storage::disk('local')->put($sourcePath, 'fixture');
        Storage::disk('local')->put($parsedPath, json_encode($items, JSON_THROW_ON_ERROR));

        return ChapterImport::create([
            'book_id' => $book->id,
            'user_id' => $creator->id,
            'status' => ChapterImport::STATUS_IMPORTING,
            'source_name' => 'source.txt',
            'source_ext' => 'txt',
            'source_path' => $sourcePath,
            'parsed_path' => $parsedPath,
            'options' => ['publish' => false],
            'total' => count($items),
        ]);
    }

    /** @return array<int, int> */
    private function importPositions(ChapterImport $import): array
    {
        return Chapter::withTrashed()
            ->where('chapter_import_id', $import->id)
            ->orderBy('import_position')
            ->pluck('import_position')
            ->map(fn ($position): int => (int) $position)
            ->all();
    }
}
