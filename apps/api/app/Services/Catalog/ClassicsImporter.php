<?php

namespace App\Services\Catalog;

use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use App\Models\Chapter;
use App\Services\MediaStorage;
use App\Services\FileGuard;
use App\Services\Import\EpubChapterParser;
use App\Services\RemoteFileFetcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class ClassicsImporter
{
    public const DEFAULT_MANIFEST = 'database/data/classics-es.json';

    private const FORMATS = ['epub', 'pdf', 'serie'];

    private const MIN_CHAPTER_CHARS = 500;

    private const MIN_CHAPTERS = 3;

    private const MAX_CHAPTERS = 400;

    private const INDEX_TITLE = '/^(?:[íi]ndices?|contenidos?|tabla de (?:materias|contenidos?)|cap[íi]tulos)\b\s*:?\s*$/iu';

    public function __construct(
        private readonly RemoteFileFetcher $remoteFiles,
        private readonly FileGuard $fileGuard,
        private readonly EpubChapterParser $parser,
        private readonly ClassicPdfBuilder $pdfBuilder,
    ) {}

    /** @return list<array<string, mixed>> */
    public function manifest(?string $path = null): array
    {
        $file = $path ?? base_path(self::DEFAULT_MANIFEST);
        if (! is_file($file)) {
            throw new InvalidArgumentException("No existe el catálogo {$file}.");
        }

        $entries = json_decode((string) file_get_contents($file), true);
        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new InvalidArgumentException('El catálogo no es una lista JSON válida.');
        }

        foreach ($entries as $i => $entry) {
            $this->assertEntry($entry, $i);
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{status:string, message:string, book_id:?int}
     */
    public function import(array $entry, bool $withFiles = true): array
    {
        $book = Book::withTrashed()->where('catalog_source', $entry['key'])->first();
        if ($book?->trashed()) {
            return ['status' => 'skipped', 'message' => 'se eliminó a mano; no se vuelve a crear', 'book_id' => $book->id];
        }

        $author = $this->author($entry['authors'][0]);
        $book ??= new Book;
        $creating = ! $book->exists;

        $book->fill([
            'title' => $entry['title'],
            'subtitle' => $entry['subtitle'] ?? null,
            'description' => $entry['description'],
            'author_id' => $author->id,
            'language' => $entry['language'] ?? 'es',
            'publication_year' => $entry['year'] ?? null,
            'access_type' => 'free',
            'is_featured' => (bool) ($entry['featured'] ?? false),
            'allow_ai_summaries' => true,
            'copyright_holder' => 'Dominio público',
            'is_original' => false,
            'is_hidden' => false,
            'cover_url' => ($entry['cover'] ?? true) ? $this->coverUrl((int) $entry['gutenberg_id']) : null,
        ]);
        $book->forceFill(['catalog_source' => $entry['key']]);

        $format = $entry['format'];
        $note = '';

        if ($format === 'pdf') {
            [$format, $note] = $this->preparePdf($book, $entry, $withFiles);
        } elseif ($format === 'serie') {
            $book->forceFill(['work_format' => 'serie', 'file_type' => 'pdf', 'file_url' => null, 'file_path' => null]);
            $book->is_published = $book->exists && $book->chapters()->exists();
            $book->save();
            if (! $book->is_published && $withFiles) {
                [$format, $note] = $this->buildChapters($book, $entry);
            }
        }

        if ($format === 'epub') {
            $book->forceFill([
                'work_format' => null,
                'file_type' => 'epub',
                'file_url' => $this->epubUrl((int) $entry['gutenberg_id'], $entry['edition'] ?? 'images'),
                'file_path' => null,
                'file_size' => null,
                'is_published' => true,
            ]);
        }

        $book->save();
        $book->syncCategoriesAndReindex(
            Category::whereIn('slug', $entry['categories'])->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $state = $book->is_published ? 'publicada' : 'pendiente de archivo';

        return [
            'status' => $creating ? 'created' : 'updated',
            'message' => trim("{$format} · {$state} {$note}"),
            'book_id' => $book->id,
        ];
    }

    /** @return array{0:string, 1:string} */
    private function preparePdf(Book $book, array $entry, bool $withFiles): array
    {
        $disk = $this->disk();
        $path = 'books/dominio-publico/'.str_replace(':', '-', $entry['key']).'.pdf';

        $book->forceFill(['work_format' => null, 'file_type' => 'pdf', 'file_url' => null]);

        if (Storage::disk($disk)->exists($path)) {
            $book->forceFill([
                'file_path' => $path,
                'file_size' => Storage::disk($disk)->size($path),
                'is_published' => true,
            ]);

            return ['pdf', ''];
        }

        $book->is_published = false;
        if (! $withFiles) {
            return ['pdf', ''];
        }

        try {
            $sections = $this->sections((int) $entry['gutenberg_id']);
            $output = tempnam(sys_get_temp_dir(), 'cbk-pdf-');
            try {
                $this->pdfBuilder->build($sections, [
                    'title' => $entry['title'],
                    'subtitle' => $entry['subtitle'] ?? null,
                    'author' => $entry['authors'][0]['name'],
                    'translators' => $entry['translators'] ?? [],
                ], $output);

                $stream = fopen($output, 'rb');
                try {
                    Storage::disk($disk)->put($path, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $size = filesize($output) ?: null;
            } finally {
                @unlink($output);
            }
        } catch (RuntimeException $e) {
            return ['epub', '(sin PDF: '.$e->getMessage().')'];
        }

        $book->forceFill(['file_path' => $path, 'file_size' => $size, 'is_published' => true]);

        return ['pdf', '(PDF generado)'];
    }

    /** @return array{0:string, 1:string} */
    private function buildChapters(Book $book, array $entry): array
    {
        try {
            $chapters = $this->chaptersFrom($this->sections((int) $entry['gutenberg_id']));
        } catch (RuntimeException $e) {
            return ['epub', '(sin capítulos: '.$e->getMessage().')'];
        }

        if (count($chapters) < self::MIN_CHAPTERS || count($chapters) > self::MAX_CHAPTERS) {
            return ['epub', '(sin capítulos: se detectaron '.count($chapters).')'];
        }

        DB::transaction(function () use ($book, $chapters) {
            foreach ($chapters as $i => $chapter) {
                Chapter::create([
                    'book_id' => $book->id,
                    'number' => $i + 1,
                    'position' => $i + 1,
                    'title' => $chapter['title'] !== '' ? $chapter['title'] : 'Capítulo '.($i + 1),
                    'body' => $chapter['body'],
                    'is_published' => true,
                    'coin_price' => 0,
                ]);
            }
        });

        $book->is_published = true;

        return ['serie', '('.count($chapters).' capítulos)'];
    }

    /**
     * @param  list<array{title:string, text:string}>  $sections
     * @return list<array{title:string, body:string}>
     */
    public function chaptersFrom(array $sections): array
    {
        $chapters = [];
        $pending = '';

        foreach ($sections as $section) {
            $text = trim($section['text']);
            if ($text === '' || preg_match(self::INDEX_TITLE, trim($section['title']))) {
                continue;
            }
            if (mb_strlen($text) < self::MIN_CHAPTER_CHARS) {
                if ($chapters !== []) {
                    $pending .= ($pending === '' ? '' : "\n\n").$text;
                }

                continue;
            }

            $title = mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $section['title']) ?? ''), 0, 200, '…');
            $body = $this->withoutLeadingTitle($text, $title);
            if ($pending !== '') {
                $body = $pending."\n\n".$body;
                $pending = '';
            }
            $chapters[] = ['title' => $title, 'body' => $body];
        }

        if ($pending !== '' && $chapters !== []) {
            $chapters[array_key_last($chapters)]['body'] .= "\n\n".$pending;
        }

        return $chapters;
    }

    private function withoutLeadingTitle(string $text, string $title): string
    {
        if ($title === '') {
            return $text;
        }
        $parts = preg_split('/\n\s*\n/u', $text, 2);
        $first = trim(preg_replace('/\s+/u', ' ', $parts[0] ?? '') ?? '');

        if (mb_strtolower($first) === mb_strtolower($title) && isset($parts[1])) {
            return trim($parts[1]);
        }

        return $text;
    }

    /** @return list<array{title:string, text:string}> */
    private function sections(int $gutenbergId): array
    {
        $remote = $this->remoteFiles->fetch(
            $this->epubUrl($gutenbergId, 'text'),
            FileGuard::WORK_MAX_BYTES_BY_EXT['epub'] ?? null,
        );

        try {
            $this->fileGuard->assertSafeEpubArchive($remote['path']);

            return array_map(
                fn (array $s) => ['title' => (string) $s['title'], 'text' => (string) $s['text']],
                $this->parser->readingSections($remote['path']),
            );
        } finally {
            @unlink($remote['path']);
        }
    }

    /** @param  array{name:string, birth_year:?int, death_year:?int}  $data */
    private function author(array $data): Author
    {
        $author = Author::firstOrCreate(
            ['slug' => Str::slug($data['name'])],
            ['name' => $data['name'], 'birth_year' => $data['birth_year'] ?? null, 'death_year' => $data['death_year'] ?? null],
        );

        $missing = array_filter([
            'birth_year' => $author->birth_year ? null : ($data['birth_year'] ?? null),
            'death_year' => $author->death_year ? null : ($data['death_year'] ?? null),
        ]);
        if ($missing !== []) {
            $author->forceFill($missing)->save();
        }

        return $author;
    }

    public function epubUrl(int $id, string $edition): string
    {
        $file = $edition === 'text' ? "pg{$id}.epub" : "pg{$id}-images.epub";

        return "https://www.gutenberg.org/cache/epub/{$id}/{$file}";
    }

    public function coverUrl(int $id): string
    {
        return "https://www.gutenberg.org/cache/epub/{$id}/pg{$id}.cover.medium.jpg";
    }

    public function disk(): string
    {
        return app(MediaStorage::class)->privateWriteDisk();
    }

    private function assertEntry(mixed $entry, int $index): void
    {
        $ok = is_array($entry)
            && is_string($entry['key'] ?? null) && preg_match('/^gutenberg:\d+$/', $entry['key'])
            && is_int($entry['gutenberg_id'] ?? null) && $entry['key'] === 'gutenberg:'.$entry['gutenberg_id']
            && is_string($entry['title'] ?? null) && trim($entry['title']) !== ''
            && is_string($entry['description'] ?? null)
            && is_array($entry['authors'] ?? null) && $entry['authors'] !== []
            && is_string($entry['authors'][0]['name'] ?? null)
            && is_array($entry['categories'] ?? null)
            && in_array($entry['format'] ?? null, self::FORMATS, true)
            && in_array($entry['edition'] ?? 'images', ['images', 'text'], true);

        if (! $ok) {
            throw new InvalidArgumentException("La entrada {$index} del catálogo no es válida.");
        }
    }
}
