<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\ComicPage;
use App\Services\Catalog\ClassicComicsImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ClassicComicsImporterTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Http::preventStrayRequests();
        $this->app->instance(ClassicComicsImporter::class, new ClassicComicsImporter(fn () => null));
    }

    public function test_comic_is_imported_once_with_ordered_pages_and_cover(): void
    {
        $this->fakeCommons([
            'File:Libro 010.png' => 'https://upload.wikimedia.org/thumb/b/libro-010.png',
            'File:Libro 002.png' => 'https://upload.wikimedia.org/thumb/a/libro-002.png',
            'File:Otra cosa.jpg' => 'https://upload.wikimedia.org/thumb/c/otra.jpg',
        ]);

        $importer = app(ClassicComicsImporter::class);
        $first = $importer->import($this->entry());
        $second = $importer->import($this->entry());

        $book = Book::first();
        $pages = ComicPage::orderBy('position')->get();

        $this->assertSame('created', $first['status']);
        $this->assertSame('updated', $second['status']);
        $this->assertSame('comic', $book->work_format);
        $this->assertTrue($book->is_published);
        $this->assertSame('commons:prueba', $book->catalog_source);
        $this->assertSame(1, $book->chapters()->count());
        $this->assertCount(2, $pages);
        $this->assertStringStartsWith('covers/classic-comics/', $book->cover_path);
        $this->assertNotSame($pages[0]->image_path, $book->cover_path);
        $this->assertTrue(Storage::disk('public')->exists($book->cover_path));
        $this->assertTrue(Storage::disk('public')->exists($pages[1]->image_path));
        $downloads = Http::recorded()
            ->map(fn ($pair) => $pair[0]->url())
            ->filter(fn (string $url) => str_contains($url, 'upload.wikimedia.org'))
            ->values()
            ->all();
        $this->assertSame([
            'https://upload.wikimedia.org/thumb/a/libro-002.png',
            'https://upload.wikimedia.org/thumb/b/libro-010.png',
        ], $downloads);
    }

    public function test_wide_scans_use_commons_thumbnails_without_tracking_params(): void
    {
        Http::fake([
            'commons.wikimedia.org/*' => Http::response(['query' => ['pages' => [
                ['title' => 'File:Libro 001.png', 'imageinfo' => [[
                    'url' => 'https://upload.wikimedia.org/o/libro-001.png?utm_source=commons',
                    'thumburl' => 'https://thumb.wikimedia.org/t/1920px-libro-001.png?utm_source=commons',
                ]]],
            ]]]),
            'thumb.wikimedia.org/*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);

        $entry = $this->entry();
        $entry['episodes'][0]['width'] = 1920;
        app(ClassicComicsImporter::class)->import($entry);

        $this->assertSame(1, ComicPage::count());
        Http::assertSent(fn (Request $r) => $r->url() === 'https://thumb.wikimedia.org/t/1920px-libro-001.png');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'iiurlwidth=1920'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'upload.wikimedia.org'));
    }

    public function test_image_info_split_across_continuations_is_collected(): void
    {
        Http::fake([
            'commons.wikimedia.org/*' => Http::sequence()
                ->push(['continue' => ['iicontinue' => 'Libro_002.png|20260101', 'continue' => '||'], 'query' => ['pages' => [
                    ['title' => 'File:Libro 001.png', 'imageinfo' => [['url' => 'https://upload.wikimedia.org/a/libro-001.png']]],
                    ['title' => 'File:Libro 002.png'],
                ]]])
                ->push(['query' => ['pages' => [
                    ['title' => 'File:Libro 001.png'],
                    ['title' => 'File:Libro 002.png', 'imageinfo' => [['url' => 'https://upload.wikimedia.org/b/libro-002.png']]],
                ]]]),
            'upload.wikimedia.org/*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);

        app(ClassicComicsImporter::class)->import($this->entry());

        $this->assertSame(2, ComicPage::count());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'iicontinue=Libro_002.png'));
    }

    public function test_images_from_other_hosts_are_rejected_and_nothing_is_kept(): void
    {
        $this->fakeCommons(['File:Libro 001.png' => 'https://evil.example.com/libro-001.png']);

        try {
            app(ClassicComicsImporter::class)->import($this->entry());
            $this->fail('Debió rechazar el origen.');
        } catch (RuntimeException $e) {
            $this->assertSame('Origen de imagen no permitido.', $e->getMessage());
        }

        $this->assertSame(0, ComicPage::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example.com'));
    }

    public function test_non_images_are_rejected(): void
    {
        Http::fake([
            'commons.wikimedia.org/*' => Http::response(['query' => ['pages' => [
                ['title' => 'File:Libro 001.png', 'imageinfo' => [['url' => 'https://upload.wikimedia.org/x/libro-001.png']]],
            ]]]),
            'upload.wikimedia.org/*' => Http::response('<html>no</html>', 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Una página no es una imagen válida.');

        app(ClassicComicsImporter::class)->import($this->entry());
    }

    public function test_the_shipped_comics_catalog_is_valid(): void
    {
        $entries = app(ClassicComicsImporter::class)->manifest();

        $this->assertNotEmpty($entries);
        foreach ($entries as $entry) {
            $this->assertLessThanOrEqual(1925, $entry['authors'][0]['death_year']);
        }
    }

    private function fakeCommons(array $files): void
    {
        $pages = [];
        foreach ($files as $title => $url) {
            $pages[] = ['title' => $title, 'imageinfo' => [['url' => $url, 'mime' => 'image/png']]];
        }

        Http::fake([
            'commons.wikimedia.org/*' => Http::response(['query' => ['pages' => $pages]]),
            'upload.wikimedia.org/*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);
    }

    private function entry(): array
    {
        return [
            'key' => 'commons:prueba',
            'title' => 'Historieta de prueba',
            'subtitle' => null,
            'authors' => [['name' => 'Rodolphe Töpffer', 'birth_year' => 1799, 'death_year' => 1846]],
            'year' => 1837,
            'language' => 'fr',
            'categories' => [],
            'featured' => false,
            'description' => 'Prueba.',
            'episodes' => [['title' => 'Álbum', 'category' => 'Prueba', 'match' => '^File:Libro \\d{3}\\.png$']],
        ];
    }
}
