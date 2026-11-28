<?php

namespace Tests\Feature;

use App\Services\RemoteFileFetcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class RemoteFileResilienceTest extends TestCase
{
    private const URL = 'https://www.gutenberg.org/cache/epub/84/pg84-images.epub';

    private RemoteFileFetcher $fetcher;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        config(['security.remote_file_hosts' => ['www.gutenberg.org', 'files.example.org']]);
        $this->fetcher = app(RemoteFileFetcher::class);
    }

    public function test_successful_download_keeps_a_private_copy(): void
    {
        Http::fake(['www.gutenberg.org/*' => Http::response('EPUB-ORIGEN', 200, ['Content-Type' => 'application/epub+zip'])]);

        $remote = $this->fetcher->fetch(self::URL);

        $this->assertSame('EPUB-ORIGEN', $this->consume($remote['path']));
        $this->assertSame('EPUB-ORIGEN', Storage::disk('local')->get($this->copyKey(self::URL)));
        $this->assertSame([$this->copyKey(self::URL)], Storage::disk('local')->files('remote-files'));
    }

    public function test_a_changed_file_replaces_the_previous_copy(): void
    {
        Storage::disk('local')->put($this->copyKey(self::URL), 'VIEJO');
        Http::fake(['www.gutenberg.org/*' => Http::response('EPUB-NUEVO', 200, ['Content-Type' => 'application/epub+zip'])]);

        $this->consume($this->fetcher->fetch(self::URL)['path']);

        $this->assertSame('EPUB-NUEVO', Storage::disk('local')->get($this->copyKey(self::URL)));
        $this->assertSame([$this->copyKey(self::URL)], Storage::disk('local')->files('remote-files'));
    }

    public function test_gutenberg_outage_uses_the_official_mirror(): void
    {
        Http::fake([
            'www.gutenberg.org/*' => Http::response('Temporarily Down for Maintenance', 503),
            'gutenberg.pglaf.org/*' => Http::response('EPUB-ESPEJO', 200, ['Content-Type' => 'application/epub+zip']),
        ]);

        $remote = $this->fetcher->fetch(self::URL);

        $this->assertSame('EPUB-ESPEJO', $this->consume($remote['path']));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://gutenberg.pglaf.org/cache/epub/84/pg84-images.epub');
        $this->assertSame('EPUB-ESPEJO', Storage::disk('local')->get($this->copyKey(self::URL)));
    }

    public function test_stored_copy_is_served_when_origin_and_mirror_fail(): void
    {
        Storage::disk('local')->put($this->copyKey(self::URL), 'EPUB-GUARDADO');
        Http::fake([
            'www.gutenberg.org/*' => Http::response('', 503),
            'gutenberg.pglaf.org/*' => Http::response('', 404),
        ]);

        $remote = $this->fetcher->fetch(self::URL);

        $this->assertNull($remote['content_type']);
        $this->assertSame('EPUB-GUARDADO', $this->consume($remote['path']));
        $this->assertTrue(Storage::disk('local')->exists($this->copyKey(self::URL)));
    }

    public function test_failure_without_mirror_or_copy_is_reported_as_before(): void
    {
        Http::fake([
            'www.gutenberg.org/*' => Http::response('', 503),
            'gutenberg.pglaf.org/*' => Http::response('', 503),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Remote file origin returned an error.');

        $this->fetcher->fetch(self::URL);
    }

    public function test_disallowed_origin_never_uses_a_mirror_or_a_copy(): void
    {
        $url = 'https://gutenberg.pglaf.org/cache/epub/84/pg84-images.epub';
        Storage::disk('local')->put($this->copyKey($url), 'NO');
        Http::fake();

        try {
            $this->fetcher->fetch($url);
            $this->fail('El origen no permitido debió rechazarse.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public function test_hosts_without_a_mirror_only_fall_back_to_the_copy(): void
    {
        $url = 'https://files.example.org/libro.epub';
        Storage::disk('local')->put($this->copyKey($url), 'COPIA');
        Http::fake(['files.example.org/*' => Http::response('', 500)]);

        $remote = $this->fetcher->fetch($url);

        $this->assertSame('COPIA', $this->consume($remote['path']));
        Http::assertSentCount(1);
    }

    public function test_copy_bigger_than_the_requested_limit_is_not_served(): void
    {
        Storage::disk('local')->put($this->copyKey(self::URL), str_repeat('x', 100));
        Http::fake([
            'www.gutenberg.org/*' => Http::response('', 503),
            'gutenberg.pglaf.org/*' => Http::response('', 503),
        ]);

        $this->expectException(RuntimeException::class);

        $this->fetcher->fetch(self::URL, 10);
    }

    public function test_mirror_redirects_are_still_revalidated(): void
    {
        Http::fake([
            'www.gutenberg.org/*' => Http::response('', 503),
            'gutenberg.pglaf.org/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/interno']),
        ]);

        try {
            $this->fetcher->fetch(self::URL);
            $this->fail('La redirección a un origen interno debió rechazarse.');
        } catch (RuntimeException $e) {
            $this->assertSame('Remote file origin returned an error.', $e->getMessage());
        }

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '127.0.0.1'));
        $this->assertFalse(Storage::disk('local')->exists($this->copyKey(self::URL)));
    }

    public function test_html_pages_are_not_kept_as_copies(): void
    {
        Http::fake(['www.gutenberg.org/*' => Http::response('<html>aviso</html>', 200, ['Content-Type' => 'text/html; charset=utf-8'])]);

        $remote = $this->fetcher->fetch(self::URL);
        @unlink($remote['path']);

        $this->assertFalse(Storage::disk('local')->exists($this->copyKey(self::URL)));
    }

    private function consume(string $path): string
    {
        $contents = (string) file_get_contents($path);
        @unlink($path);

        return $contents;
    }

    private function copyKey(string $url): string
    {
        return 'remote-files/'.sha1($url);
    }
}
