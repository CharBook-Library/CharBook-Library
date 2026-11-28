<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Services\Covers\CoverMirror;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MirrorBookCoversTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('r2_covers');
        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_cover_saved_with_an_old_host_uses_the_current_host(): void
    {
        Storage::disk('public')->put('covers/abc.jpg', 'cover image');
        $book = $this->book([
            'cover_url' => 'https://viejo-tunel.ngrok-free.dev/storage/covers/abc.jpg',
            'cover_path' => 'covers/abc.jpg',
        ]);

        $this->assertSame(Storage::disk('public')->url('covers/abc.jpg'), $book->cover);
    }

    public function test_missing_internal_cover_does_not_fall_back_to_its_old_host_url(): void
    {
        $book = $this->book([
            'cover_url' => 'https://viejo-tunel.ngrok-free.dev/storage/covers/abc.jpg',
            'cover_path' => 'covers/abc.jpg',
        ]);

        $this->assertNull($book->cover);
    }

    public function test_external_cover_without_copy_keeps_its_url(): void
    {
        $book = $this->book(['cover_url' => 'https://covers.openlibrary.org/b/id/1-L.jpg']);

        $this->assertSame('https://covers.openlibrary.org/b/id/1-L.jpg', $book->cover);
    }

    public function test_uploaded_r2_cover_still_uses_r2(): void
    {
        $this->app->detectEnvironment(static fn () => 'production');
        Config::set([
            'filesystems.disks.r2_covers.key' => 'test-key',
            'filesystems.disks.r2_covers.secret' => 'test-secret',
            'filesystems.disks.r2_covers.bucket' => 'charbook-covers',
            'filesystems.disks.r2_covers.endpoint' => 'https://account-id.r2.cloudflarestorage.com',
            'filesystems.disks.r2_covers.url' => 'https://media.charbooklibrary.com',
        ]);
        Storage::forgetDisk('r2_covers');
        Storage::fake('r2_covers');
        Storage::disk('r2_covers')->put('covers/subida.jpg', 'cover image');

        $book = $this->book(['cover_url' => null, 'cover_path' => 'covers/subida.jpg']);

        $this->assertSame(Storage::disk('r2_covers')->url('covers/subida.jpg'), $book->cover);
    }

    public function test_external_cover_is_copied_and_served_from_our_storage(): void
    {
        $url = 'https://covers.openlibrary.org/b/olid/OL1M-L.jpg';
        Http::fake([
            'covers.openlibrary.org/*' => Http::response('', 302, ['Location' => 'https://archive.org/download/x/1-L.jpg']),
            'ia800803.us.archive.org/*' => Http::response($this->png(300, 450), 200, ['Content-Type' => 'image/png']),
            'https://archive.org/*' => Http::response('', 302, ['Location' => 'https://ia800803.us.archive.org/view_archive.php?file=1-L.jpg']),
        ]);
        $book = $this->book(['cover_url' => $url]);

        $this->artisan('charbook:mirror-covers')->assertSuccessful();

        $book->refresh();
        $expected = CoverMirror::DIR.'/'.sha1($url).'.png';
        $this->assertSame($expected, $book->cover_path);
        $this->assertSame($url, $book->cover_url);
        Storage::disk('public')->assertExists($expected);
        $this->assertSame(Storage::disk('public')->url($expected), $book->cover);
    }

    public function test_gutenberg_outage_falls_back_to_the_official_mirror(): void
    {
        $url = 'https://www.gutenberg.org/cache/epub/45438/pg45438.cover.medium.jpg';
        Http::fake([
            'www.gutenberg.org/*' => Http::response('Temporarily Down for Maintenance', 503),
            'gutenberg.pglaf.org/cache/epub/45438/*' => Http::response($this->png(183, 300), 200),
        ]);
        $book = $this->book(['cover_url' => $url]);

        $this->artisan('charbook:mirror-covers')->assertSuccessful();

        $this->assertSame(CoverMirror::DIR.'/'.sha1($url).'.png', $book->fresh()->cover_path);
    }

    public function test_placeholder_images_are_not_used_as_covers(): void
    {
        Http::fake(['covers.openlibrary.org/*' => Http::response($this->png(1, 1), 200)]);
        $book = $this->book(['cover_url' => 'https://covers.openlibrary.org/b/olid/OL2M-L.jpg']);

        $this->artisan('charbook:mirror-covers')->assertSuccessful();

        $this->assertNull($book->fresh()->cover_path);
        $this->assertSame([], Storage::disk('public')->allFiles(CoverMirror::DIR));
    }

    public function test_unknown_hosts_and_uploaded_covers_are_left_alone(): void
    {
        $unknown = $this->book(['cover_url' => 'https://ejemplo.com/portada.jpg']);
        $uploaded = $this->book(['cover_url' => 'http://localhost:8000/storage/covers/x.jpg', 'cover_path' => 'covers/x.jpg']);

        $this->artisan('charbook:mirror-covers')
            ->expectsOutput('No hay portadas externas pendientes de copiar.')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($unknown->fresh()->cover_path);
        $this->assertSame('covers/x.jpg', $uploaded->fresh()->cover_path);
    }

    public function test_changed_url_stops_using_the_old_copy_and_gets_a_new_one(): void
    {
        $old = 'https://covers.openlibrary.org/b/olid/OL3M-L.jpg';
        $new = 'https://covers.openlibrary.org/b/olid/OL4M-L.jpg';
        $oldPath = CoverMirror::DIR.'/'.sha1($old).'.png';
        Storage::disk('public')->put($oldPath, $this->png(300, 450));
        $book = $this->book(['cover_url' => $new, 'cover_path' => $oldPath]);

        $this->assertSame($new, $book->cover);

        Http::fake(['covers.openlibrary.org/*' => Http::response($this->png(300, 450), 200)]);
        $this->artisan('charbook:mirror-covers')->assertSuccessful();

        $newPath = CoverMirror::DIR.'/'.sha1($new).'.png';
        $this->assertSame($newPath, $book->fresh()->cover_path);
        Storage::disk('public')->assertMissing($oldPath);
    }

    public function test_dry_run_and_recent_failures_do_not_download(): void
    {
        $book = $this->book(['cover_url' => 'https://covers.openlibrary.org/b/olid/OL5M-L.jpg']);

        $this->artisan('charbook:mirror-covers --dry-run')->assertSuccessful();
        Http::assertNothingSent();

        Http::fake(['covers.openlibrary.org/*' => Http::response('caído', 500)]);
        $this->artisan('charbook:mirror-covers')->assertSuccessful();
        Http::assertSentCount(1);

        $this->artisan('charbook:mirror-covers')
            ->expectsOutput('No hay portadas externas pendientes de copiar.')
            ->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertNull($book->fresh()->cover_path);
    }

    private function book(array $attrs): Book
    {
        return Book::factory()->create(array_merge([
            'author_id' => Author::factory(),
            'cover_url' => null,
            'cover_path' => null,
        ], $attrs));
    }

    private function png(int $w, int $h): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        };
        $raw = str_repeat("\0".str_repeat("\x80", $w), $h);

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0))
            .$chunk('IDAT', gzcompress($raw))
            .$chunk('IEND', '');
    }
}
