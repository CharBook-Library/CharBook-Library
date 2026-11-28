<?php

namespace Tests\Unit;

use App\Services\RemoteFileFetcher;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class RemoteFileFetcherTest extends TestCase
{
    private RemoteFileFetcher $fetcher;

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.remote_file_hosts' => ['www.gutenberg.org']]);
        $this->fetcher = app(RemoteFileFetcher::class);
    }

    public function test_policy_allows_only_exact_https_hosts(): void
    {
        $this->assertTrue($this->fetcher->isAllowed(
            'https://www.gutenberg.org/cache/epub/2000/book.epub'
        ));
        $this->assertFalse($this->fetcher->isAllowed('http://www.gutenberg.org/book.epub'));
        $this->assertFalse($this->fetcher->isAllowed('https://gutenberg.org/book.epub'));
        $this->assertFalse($this->fetcher->isAllowed('https://www.gutenberg.org.evil.test/book.epub'));
        $this->assertFalse($this->fetcher->isAllowed('https://user@www.gutenberg.org/book.epub'));
        $this->assertFalse($this->fetcher->isAllowed('https://127.0.0.1/book.epub'));
        $this->assertFalse($this->fetcher->isAllowed('https://www.gutenberg.org/book.epub#fragment'));
    }

    public function test_redirects_are_revalidated_before_the_next_request(): void
    {
        Http::fake([
            'https://www.gutenberg.org/start' => Http::response('', 302, [
                'Location' => 'http://127.0.0.1/internal',
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);

        try {
            $this->fetcher->fetch('https://www.gutenberg.org/start');
        } finally {
            Http::assertSentCount(1);
        }
    }
}
