<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Category;
use App\Services\Catalog\ClassicsImporter;
use App\Services\Import\EpubChapterParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClassicsImporterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('r2_books');
        Http::preventStrayRequests();
        config(['security.remote_file_hosts' => ['www.gutenberg.org']]);
        config(['filesystems.disks.r2_books.bucket' => null]);

        foreach (['clasicos' => 'Clásicos', 'ficcion' => 'Ficción', 'poesia' => 'Poesía'] as $slug => $name) {
            Category::create(['name' => $name, 'slug' => $slug]);
        }
    }

    public function test_epub_classic_is_created_once_with_its_author_and_categories(): void
    {
        $importer = app(ClassicsImporter::class);

        $first = $importer->import($this->entry('epub'));
        $second = $importer->import($this->entry('epub', ['title' => 'Marianela (edición revisada)']));

        $this->assertSame('created', $first['status']);
        $this->assertSame('updated', $second['status']);
        $this->assertSame(1, Book::count());

        $book = Book::with(['author', 'categories'])->first();
        $this->assertSame('Marianela (edición revisada)', $book->title);
        $this->assertSame('gutenberg:77', $book->catalog_source);
        $this->assertSame('epub', $book->file_type);
        $this->assertSame('https://www.gutenberg.org/cache/epub/77/pg77-images.epub', $book->file_url);
        $this->assertTrue($book->is_published);
        $this->assertSame('free', $book->access_type);
        $this->assertSame('Benito Pérez Galdós', $book->author->name);
        $this->assertSame(1920, $book->author->death_year);
        $this->assertEqualsCanonicalizing(['clasicos', 'ficcion'], $book->categories->pluck('slug')->all());
        $this->assertSame('https://www.gutenberg.org/cache/epub/77/pg77.cover.medium.jpg', $book->cover_url);
        Http::assertNothingSent();
    }

    public function test_pdf_classic_is_generated_without_the_distributor_notice(): void
    {
        Http::fake(['www.gutenberg.org/cache/epub/77/pg77.epub' => Http::response($this->epub(), 200, ['Content-Type' => 'application/epub+zip'])]);

        $result = app(ClassicsImporter::class)->import($this->entry('pdf'));

        $book = Book::first();
        $this->assertSame('pdf', $book->file_type);
        $this->assertSame('books/dominio-publico/gutenberg-77.pdf', $book->file_path);
        $this->assertTrue($book->is_published);
        $this->assertStringContainsString('PDF generado', $result['message']);
        $this->assertStringStartsWith('%PDF-', Storage::disk('public')->get($book->file_path));
        $this->assertGreaterThan(1000, $book->file_size);
    }

    public function test_pdf_is_left_pending_when_files_are_skipped(): void
    {
        app(ClassicsImporter::class)->import($this->entry('pdf'), withFiles: false);

        $book = Book::first();
        $this->assertFalse($book->is_published);
        $this->assertNull($book->file_path);
        Http::assertNothingSent();
    }

    public function test_serial_classic_gets_clean_free_chapters(): void
    {
        Http::fake(['www.gutenberg.org/cache/epub/77/pg77.epub' => Http::response($this->epub(), 200, ['Content-Type' => 'application/epub+zip'])]);

        app(ClassicsImporter::class)->import($this->entry('serie'));
        app(ClassicsImporter::class)->import($this->entry('serie'));

        $book = Book::first();
        $chapters = $book->chapters()->orderBy('number')->get();

        $this->assertSame('serie', $book->work_format);
        $this->assertTrue($book->is_published);
        $this->assertCount(4, $chapters);
        $this->assertSame('-I- Perdido', $chapters[0]->title);
        $this->assertStringStartsWith('Se puso el sol', $chapters[0]->body);
        $this->assertSame(0, (int) $chapters[0]->coin_price);
        $this->assertTrue($chapters->every(fn ($c) => $c->is_published));
        foreach ($chapters as $chapter) {
            $this->assertStringNotContainsStringIgnoringCase('gutenberg', $chapter->body);
        }
        Http::assertSentCount(1);
    }

    public function test_index_pages_and_part_titles_are_not_separate_chapters(): void
    {
        $long = str_repeat('Texto de capítulo con suficiente extensión. ', 20);

        $chapters = app(ClassicsImporter::class)->chaptersFrom([
            ['title' => 'Marianela', 'text' => 'Marianela. Por Benito Pérez Galdós'],
            ['title' => 'ÍNDICE', 'text' => $long],
            ['title' => 'I', 'text' => "I\n\n".$long],
            ['title' => 'PRIMERA PARTE', 'text' => 'PRIMERA PARTE'],
            ['title' => 'II', 'text' => $long],
        ]);

        $this->assertSame(['I', 'II'], array_column($chapters, 'title'));
        $this->assertStringStartsWith('Texto de capítulo', $chapters[0]['body']);
        $this->assertStringStartsWith('PRIMERA PARTE', $chapters[1]['body']);
    }

    public function test_manually_deleted_classics_are_not_recreated(): void
    {
        $importer = app(ClassicsImporter::class);
        $importer->import($this->entry('epub'));
        Book::first()->delete();

        $result = $importer->import($this->entry('epub'));

        $this->assertSame('skipped', $result['status']);
        $this->assertSame(0, Book::count());
        $this->assertSame(1, Book::withTrashed()->count());
    }

    public function test_reading_sections_drop_the_distributor_header_and_license(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'epub');
        file_put_contents($path, $this->epub());

        try {
            $sections = (new EpubChapterParser)->readingSections($path);
        } finally {
            @unlink($path);
        }

        $all = implode("\n", array_column($sections, 'text'));
        $this->assertStringNotContainsStringIgnoringCase('project gutenberg', $all);
        $this->assertStringContainsString('Se puso el sol', $sections[0]['text']);
        $this->assertStringContainsString('Fin de la novela', end($sections)['text']);
    }

    public function test_credit_lines_around_the_markers_are_removed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'epub');
        file_put_contents($path, $this->epub(legacyCredits: true));

        try {
            $sections = (new EpubChapterParser)->readingSections($path);
        } finally {
            @unlink($path);
        }

        $all = implode("\n", array_column($sections, 'text'));
        $this->assertStringNotContainsStringIgnoringCase('gutenberg', $all);
        $this->assertStringNotContainsString('Images of the original pages', $all);
        $this->assertStringStartsWith('-I- Perdido', $sections[0]['text']);
        $this->assertStringContainsString('Fin de la novela.', end($sections)['text']);
    }

    public function test_the_shipped_catalog_is_valid(): void
    {
        $entries = app(ClassicsImporter::class)->manifest();

        $this->assertGreaterThan(300, count($entries));
        $this->assertSame(count($entries), count(array_unique(array_column($entries, 'key'))));
        foreach ($entries as $entry) {
            $this->assertContains('clasicos', $entry['categories'], $entry['key']);
            foreach ($entry['authors'] as $author) {
                if ($author['death_year'] !== null) {
                    $this->assertLessThanOrEqual(1925, $author['death_year'], $entry['key']);
                }
            }
        }
    }

    public function test_command_imports_only_the_requested_entries(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'catalog');
        file_put_contents($file, json_encode([
            $this->entry('epub'),
            $this->entry('epub', ['key' => 'gutenberg:88', 'gutenberg_id' => 88, 'title' => 'Otra obra']),
        ]));

        try {
            $this->artisan('charbook:import-classics', ['--file' => $file, '--dry-run' => true])
                ->expectsOutput('[DRY-RUN] 2 obras en el catálogo.')
                ->assertSuccessful();
            $this->assertSame(0, Book::count());

            $this->artisan('charbook:import-classics', ['--file' => $file, '--only' => ['88']])
                ->expectsOutputToContain('Otra obra')
                ->expectsOutput('Nuevas: 1. Actualizadas: 0. Omitidas: 0. Con error: 0.')
                ->assertSuccessful();
        } finally {
            @unlink($file);
        }

        $this->assertSame(['gutenberg:88'], Book::pluck('catalog_source')->all());
    }

    private function entry(string $format, array $overrides = []): array
    {
        return array_merge([
            'key' => 'gutenberg:77',
            'gutenberg_id' => 77,
            'title' => 'Marianela',
            'subtitle' => null,
            'authors' => [['name' => 'Benito Pérez Galdós', 'birth_year' => 1843, 'death_year' => 1920]],
            'translators' => [],
            'language' => 'es',
            'year' => 1878,
            'categories' => ['clasicos', 'ficcion'],
            'description' => 'Novela de Galdós.',
            'format' => $format,
            'edition' => 'images',
            'cover' => true,
            'featured' => true,
        ], $overrides);
    }

    private function epub(bool $legacyCredits = false): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'epub');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');

        $page = fn (string $body) => '<?xml version="1.0" encoding="utf-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Prueba</title></head><body>'.$body.'</body></html>';
        $long = fn (string $start) => '<p>'.$start.' '.str_repeat('La tarde caía lentamente sobre las minas de Socartes y el viento traía olor a tierra mojada. ', 8).'</p>';

        $files = [
            'header' => '<div><p>The Project Gutenberg eBook of Prueba</p><p>This eBook is for the use of anyone anywhere.</p><p>*** START OF THE PROJECT GUTENBERG EBOOK PRUEBA ***</p></div>',
            'creditos' => $legacyCredits ? '<p>The Project Gutenberg eBook, Prueba, by Benito</p><p>Note: Images of the original pages are available through Internet Archive.</p>' : '',
            'uno' => '<h2>-I- Perdido</h2>'.$long('Se puso el sol.'),
            'dos' => '<h2>-II- Guiado</h2>'.$long('Pablo caminaba.'),
            'tres' => '<h2>-III- Un diálogo</h2>'.$long('Ella respondió.'),
            'cuatro' => '<h2>-IV- Adiós</h2>'.$long('Fin de la novela.').($legacyCredits ? '<p>End of Project Gutenberg\'s Prueba, by Benito</p>' : ''),
            'footer' => '<div><p>*** END OF THE PROJECT GUTENBERG EBOOK PRUEBA ***</p><p>THE FULL PROJECT GUTENBERG LICENSE. Please read this before you distribute.</p></div>',
        ];
        $nav = '<nav epub:type="toc" xmlns:epub="http://www.idpf.org/2007/ops"><ol>'
            .'<li><a href="uno.xhtml">-I- Perdido</a></li><li><a href="dos.xhtml">-II- Guiado</a></li>'
            .'<li><a href="tres.xhtml">-III- Un diálogo</a></li><li><a href="cuatro.xhtml">-IV- Adiós</a></li></ol></nav>';
        $zip->addFromString('OEBPS/nav.xhtml', $page($nav));

        $manifest = '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>';
        $spine = '';
        foreach (array_filter($files) as $id => $body) {
            $zip->addFromString("OEBPS/{$id}.xhtml", $page($body));
            $manifest .= "<item id=\"{$id}\" href=\"{$id}.xhtml\" media-type=\"application/xhtml+xml\"/>";
            $spine .= "<itemref idref=\"{$id}\"/>";
        }
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="id">prueba</dc:identifier><dc:title>Prueba</dc:title><dc:language>es</dc:language></metadata><manifest>'.$manifest.'</manifest><spine>'.$spine.'</spine></package>');
        $zip->close();

        $bytes = file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
