<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrepareBookReadingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://www.gutenberg.org/cache/epub/84/pg84-images.epub';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('r2_books');
        Http::preventStrayRequests();
        Http::fake([]);
        config(['security.remote_file_hosts' => ['www.gutenberg.org']]);
    }

    public function test_published_epubs_are_prepared_once(): void
    {
        Storage::disk('public')->put('books/libro.epub', $this->epub());
        $book = $this->book(['file_path' => 'books/libro.epub']);
        $this->book(['file_path' => 'books/libro.epub', 'is_hidden' => true]);
        $this->book(['file_path' => 'books/libro.epub', 'is_published' => false]);
        $this->book(['file_path' => 'books/libro.pdf', 'file_type' => 'pdf']);

        $this->artisan('charbook:prepare-readings')
            ->expectsOutputToContain("#{$book->id}")
            ->expectsOutput('Lecturas preparadas: 1. Sin preparar: 0.')
            ->assertSuccessful();

        $this->assertCount(1, Storage::disk('local')->files('reading-text'));

        $this->artisan('charbook:prepare-readings')
            ->expectsOutput('No hay lecturas pendientes de preparar.')
            ->assertSuccessful();
    }

    public function test_link_only_epub_is_prepared_through_the_mirror_and_survives_views(): void
    {
        Http::fake([
            'www.gutenberg.org/*' => Http::response('', 503),
            'gutenberg.pglaf.org/*' => Http::response($this->epub(), 200, ['Content-Type' => 'application/epub+zip']),
        ]);
        $book = $this->book(['file_url' => self::URL]);

        $this->artisan('charbook:prepare-readings')
            ->expectsOutput('Lecturas preparadas: 1. Sin preparar: 0.')
            ->assertSuccessful();
        Http::assertSentCount(2);

        $book->forceFill(['views_count' => 5])->save();
        $book->touch();

        $this->getJson("/api/books/{$book->slug}/reading-text")
            ->assertOk()
            ->assertJsonCount(3, 'data.sections');
        Http::assertSentCount(2);
    }

    public function test_link_only_epub_opens_from_the_stored_copy_when_both_sites_fail(): void
    {
        Storage::disk('local')->put('remote-files/'.sha1(self::URL), $this->epub());
        Http::fake([
            'www.gutenberg.org/*' => Http::response('', 503),
            'gutenberg.pglaf.org/*' => Http::response('', 503),
        ]);
        $book = $this->book(['file_url' => self::URL]);

        $this->getJson("/api/books/{$book->slug}/reading-text")
            ->assertOk()
            ->assertJsonPath('data.sections.0.title', 'Capítulo primero');
    }

    public function test_failures_wait_before_retrying(): void
    {
        Http::fake([
            'www.gutenberg.org/*' => Http::response('', 503),
            'gutenberg.pglaf.org/*' => Http::response('', 503),
        ]);
        $book = $this->book(['file_url' => self::URL]);

        $this->artisan('charbook:prepare-readings')
            ->expectsOutputToContain("✗ #{$book->id}")
            ->expectsOutput('Lecturas preparadas: 0. Sin preparar: 1.')
            ->assertSuccessful();
        Http::assertSentCount(4);

        $this->artisan('charbook:prepare-readings')
            ->expectsOutput('No hay lecturas pendientes de preparar.')
            ->assertSuccessful();
        Http::assertSentCount(4);

        $this->artisan('charbook:prepare-readings --retry-failed')->assertSuccessful();
        Http::assertSentCount(8);
    }

    public function test_gutenberg_text_only_edition_is_used_for_reading(): void
    {
        Http::fake([
            'www.gutenberg.org/cache/epub/84/pg84.epub' => Http::response($this->epub(), 200, ['Content-Type' => 'application/epub+zip']),
        ]);
        $book = $this->book(['file_url' => self::URL]);

        $this->getJson("/api/books/{$book->slug}/reading-text")
            ->assertOk()
            ->assertJsonCount(3, 'data.sections');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://www.gutenberg.org/cache/epub/84/pg84.epub');
    }

    public function test_illustrated_edition_is_used_when_the_text_only_one_is_missing(): void
    {
        Http::fake([
            'www.gutenberg.org/cache/epub/84/pg84.epub' => Http::response('', 404),
            'gutenberg.pglaf.org/cache/epub/84/pg84.epub' => Http::response('', 404),
            'www.gutenberg.org/cache/epub/84/pg84-images.epub' => Http::response($this->epub(), 200, ['Content-Type' => 'application/epub+zip']),
        ]);
        $book = $this->book(['file_url' => self::URL]);

        $this->getJson("/api/books/{$book->slug}/reading-text")
            ->assertOk()
            ->assertJsonPath('data.sections.2.title', 'El regreso');

        Http::assertSent(fn ($request) => $request->url() === self::URL);
    }

    public function test_dry_run_only_lists(): void
    {
        $book = $this->book(['file_url' => self::URL]);

        $this->artisan('charbook:prepare-readings --dry-run')
            ->expectsOutput("#{$book->id} {$book->title}")
            ->expectsOutput('[DRY-RUN] Prepararía 1 lecturas.')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('local')->files('reading-text'));
    }

    private function book(array $attrs): Book
    {
        return Book::factory()->create(array_merge([
            'author_id' => Author::factory(),
            'is_published' => true,
            'is_hidden' => false,
            'access_type' => 'free',
            'work_format' => null,
            'file_type' => 'epub',
            'file_path' => null,
            'file_url' => null,
            'file_size' => null,
        ], $attrs));
    }

    private function epub(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'epub');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');

        $page = fn (string $body) => '<?xml version="1.0" encoding="utf-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Libro de prueba</title></head><body>'.$body.'</body></html>';
        $zip->addFromString('OEBPS/nav.xhtml', $page('<nav epub:type="toc" xmlns:epub="http://www.idpf.org/2007/ops"><ol><li><a href="uno.xhtml">Capítulo primero</a></li><li><a href="uno.xhtml#b">Segunda parte</a></li><li><a href="dos.xhtml">El regreso</a></li></ol></nav>'));
        $zip->addFromString('OEBPS/uno.xhtml', $page('<h1>I</h1><p>La casa del río seguía en pie.</p><p id="b">Nadie vivía en ella.</p>'));
        $zip->addFromString('OEBPS/dos.xhtml', $page('<h2>Capítulo II</h2><p>Nadie lo esperaba.</p>'));
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="id">prueba</dc:identifier><dc:title>Libro</dc:title><dc:language>es</dc:language></metadata><manifest>'
            .'<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>'
            .'<item id="uno" href="uno.xhtml" media-type="application/xhtml+xml"/>'
            .'<item id="dos" href="dos.xhtml" media-type="application/xhtml+xml"/>'
            .'</manifest><spine><itemref idref="nav"/><itemref idref="uno"/><itemref idref="dos"/></spine></package>');
        $zip->close();

        $bytes = file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
