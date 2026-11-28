<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class R2ReadOnlyVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->detectEnvironment(static fn () => 'production');
        Config::set([
            'filesystems.disks.r2_books.key' => 'test-books-key',
            'filesystems.disks.r2_books.secret' => 'test-books-secret',
            'filesystems.disks.r2_books.bucket' => 'charbook-books',
            'filesystems.disks.r2_books.endpoint' => 'https://account-id.r2.cloudflarestorage.com',
            'filesystems.disks.r2_books.url' => null,
            'filesystems.disks.r2_covers.key' => 'test-covers-key',
            'filesystems.disks.r2_covers.secret' => 'test-covers-secret',
            'filesystems.disks.r2_covers.bucket' => 'charbook-covers',
            'filesystems.disks.r2_covers.endpoint' => 'https://account-id.r2.cloudflarestorage.com',
            'filesystems.disks.r2_covers.url' => 'https://media.charbooklibrary.com',
        ]);

        Storage::fake('r2_books');
        Storage::fake('r2_covers', ['url' => 'https://media.charbooklibrary.com']);
        Storage::fake('public');
        Http::preventStrayRequests();
    }

    public function test_read_only_command_reads_existing_private_and_public_objects_without_mutating_them(): void
    {
        Storage::disk('r2_books')->put('books/existing.epub', 'private EPUB bytes');
        Storage::disk('r2_covers')->put('covers/existing.jpg', 'public cover bytes');
        Http::fake([
            'https://media.charbooklibrary.com/*' => Http::response('', 200),
        ]);

        $output = new BufferedOutput;
        $exitCode = $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->call('r2:verify-read', [
            '--book-path' => 'books/existing.epub',
            '--cover-path' => 'covers/existing.jpg',
        ], $output);
        $text = $output->fetch();

        $this->assertSame(0, $exitCode, $text);
        $this->assertStringContainsString('charbook-books: HeadObject y lectura autorizada', $text);
        $this->assertStringContainsString('charbook-covers: HeadObject autenticado correcto', $text);
        $this->assertStringContainsString('media.charbooklibrary.com: HEAD HTTPS correcto (HTTP 200)', $text);
        foreach ([
            'test-books-key',
            'test-books-secret',
            'test-covers-key',
            'test-covers-secret',
            'account-id.r2.cloudflarestorage.com',
            'books/existing.epub',
            'private EPUB bytes',
            'X-Amz-',
        ] as $sensitiveValue) {
            $this->assertStringNotContainsString($sensitiveValue, $text);
        }

        Http::assertSent(fn ($request): bool => $request->method() === 'HEAD'
            && $request->url() === 'https://media.charbooklibrary.com/covers/existing.jpg');
        $this->assertSame(['books/existing.epub'], Storage::disk('r2_books')->allFiles());
        $this->assertSame(['covers/existing.jpg'], Storage::disk('r2_covers')->allFiles());
    }

    public function test_private_read_fails_closed_when_object_only_exists_on_public_disk(): void
    {
        Storage::disk('public')->put('books/legacy.epub', 'public legacy copy');

        $this->artisan('r2:verify-read', [
            '--book-path' => 'books/legacy.epub',
            '--cover-path' => 'covers/missing.jpg',
        ])->assertFailed();

        $this->assertSame(['books/legacy.epub'], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('r2_books')->allFiles());
        Http::assertNothingSent();
    }

    public function test_missing_cover_object_fails_at_authenticated_headobject_without_local_fallback_or_https_request(): void
    {
        Storage::disk('r2_books')->put('books/existing.epub', 'private EPUB bytes');
        Storage::disk('public')->put('covers/legacy.jpg', 'legacy cover bytes');

        $output = new BufferedOutput;
        $exitCode = $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->call('r2:verify-read', [
            '--book-path' => 'books/existing.epub',
            '--cover-path' => 'covers/missing.jpg',
        ], $output);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('charbook-covers: no se confirmó el objeto', $output->fetch());
        $this->assertSame(['covers/legacy.jpg'], Storage::disk('public')->allFiles());
        Http::assertNothingSent();
    }

    public function test_private_bucket_rejects_a_public_url_configuration(): void
    {
        Config::set('filesystems.disks.r2_books.url', 'https://media.charbooklibrary.com');

        $this->artisan('r2:verify-read', [
            '--book-path' => 'books/existing.epub',
            '--cover-path' => 'covers/existing.jpg',
        ])->assertFailed();

        $this->assertSame([], Storage::disk('r2_books')->allFiles());
        Http::assertNothingSent();
    }
}
