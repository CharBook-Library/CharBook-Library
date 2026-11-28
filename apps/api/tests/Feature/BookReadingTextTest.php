<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookReadingTextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('r2_books');
    }

    public function test_public_epub_is_returned_as_readable_sections_with_spine_indexes(): void
    {
        $book = $this->epubBook();

        $response = $this->getJson("/api/books/{$book->slug}/reading-text")->assertOk();

        $response->assertJsonPath('data.format', 'epub');
        $sections = $response->json('data.sections');
        $this->assertCount(3, $sections);
        $this->assertSame([2, 2, 3], array_column($sections, 'index'));
        $this->assertSame([0, 1, 0], array_column($sections, 'part'));
        $this->assertSame(['Capítulo primero', 'Segunda parte', 'El regreso'], array_column($sections, 'title'));
        $this->assertStringContainsString('La casa del río seguía en pie.', $sections[0]['text']);
        $this->assertStringNotContainsString('Nadie vivía en ella.', $sections[0]['text']);
        $this->assertSame('Nadie vivía en ella.', $sections[1]['text']);
        $this->assertStringContainsString("Nadie lo esperaba.\n\nTodos salieron a verlo.", $sections[2]['text']);
        $this->assertStringContainsString("Verso uno\nVerso dos", $sections[2]['text']);
    }

    public function test_sections_are_cached_by_file_fingerprint(): void
    {
        $book = $this->epubBook();

        $this->getJson("/api/books/{$book->slug}/reading-text")->assertOk();

        $files = Storage::disk('local')->files('reading-text');
        $this->assertCount(1, $files);
        $this->assertStringStartsWith($book->id.'-', basename($files[0]));

        $this->getJson("/api/books/{$book->slug}/reading-text")->assertOk();
        $this->assertSame($files, Storage::disk('local')->files('reading-text'));
    }

    public function test_protected_epub_requires_an_account_with_access(): void
    {
        $book = $this->epubBook(['access_type' => 'premium']);

        $this->getJson("/api/books/{$book->slug}/reading-text")->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/books/{$book->slug}/reading-text")->assertForbidden();
    }

    public function test_owner_can_read_a_protected_epub(): void
    {
        $owner = User::factory()->create();
        $book = $this->epubBook(['access_type' => 'premium', 'creator_id' => $owner->id]);
        Sanctum::actingAs($owner);

        $this->getJson("/api/books/{$book->slug}/reading-text")
            ->assertOk()
            ->assertJsonCount(3, 'data.sections');
    }

    public function test_hidden_book_is_not_disclosed(): void
    {
        $book = $this->epubBook(['is_hidden' => true]);

        $this->getJson("/api/books/{$book->slug}/reading-text")->assertNotFound();
    }

    public function test_non_epub_work_is_rejected(): void
    {
        $book = $this->epubBook(['file_type' => 'pdf', 'file_path' => 'books/libro.pdf']);
        Storage::disk('public')->put('books/libro.pdf', '%PDF-1.4 prueba');

        $this->getJson("/api/books/{$book->slug}/reading-text")->assertStatus(422);
    }

    public function test_unreadable_file_returns_a_friendly_error(): void
    {
        $book = $this->epubBook();
        Storage::disk('public')->put('books/libro.epub', 'esto no es un epub');

        $this->getJson("/api/books/{$book->slug}/reading-text")
            ->assertStatus(503)
            ->assertJsonPath('message', 'No se pudo leer el archivo de esta obra.');
    }

    private function epubBook(array $attrs = []): Book
    {
        Storage::disk('public')->put('books/libro.epub', $this->epub());

        return Book::factory()->create(array_merge([
            'author_id' => Author::factory(),
            'is_published' => true,
            'is_hidden' => false,
            'access_type' => 'free',
            'work_format' => null,
            'file_type' => 'epub',
            'file_path' => 'books/libro.epub',
            'file_url' => null,
            'file_size' => 2048,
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
        $zip->addFromString('OEBPS/portada.xhtml', $page('<div><img src="portada.png" alt=""/></div>'));
        $zip->addFromString('OEBPS/uno.xhtml', $page("<h1>I</h1><p>La casa del río\n    seguía en pie.</p><p id=\"b\">Nadie vivía en ella.</p>"));
        $zip->addFromString('OEBPS/dos.xhtml', $page('<h2>Capítulo II</h2><p>Nadie lo esperaba.</p><p>Todos salieron a verlo.</p><p>Verso uno<br/>Verso dos</p>'));

        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="id">prueba</dc:identifier><dc:title>Libro</dc:title><dc:language>es</dc:language></metadata><manifest>'
            .'<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>'
            .'<item id="portada" href="portada.xhtml" media-type="application/xhtml+xml"/>'
            .'<item id="uno" href="uno.xhtml" media-type="application/xhtml+xml"/>'
            .'<item id="dos" href="dos.xhtml" media-type="application/xhtml+xml"/>'
            .'</manifest><spine><itemref idref="nav"/><itemref idref="portada"/><itemref idref="uno"/><itemref idref="dos"/></spine></package>');
        $zip->close();

        $bytes = file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
