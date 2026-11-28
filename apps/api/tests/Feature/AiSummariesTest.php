<?php

namespace Tests\Feature;

use App\Contracts\SummaryProvider;
use App\Models\AiSummary;
use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\Summaries\SummaryException;
use App\Services\Summaries\SummaryResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiSummariesTest extends TestCase
{
    use RefreshDatabase;

    private FakeSummaryProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('ai.summaries.enabled', true);
        $this->provider = new FakeSummaryProvider;
        $this->app->instance(SummaryProvider::class, $this->provider);
    }

    public function test_requires_premium_plus(): void
    {
        $book = $this->work();
        $this->chapter($book, 1);
        Sanctum::actingAs($this->subscribed('premium'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])->assertForbidden();
        $this->assertSame([], $this->provider->calls);
    }

    public function test_is_unavailable_without_a_configured_provider(): void
    {
        $this->app->forgetInstance(SummaryProvider::class);
        $book = $this->work();
        $this->chapter($book, 1);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_summaries_unavailable');
    }

    public function test_entitlement_state_follows_provider_availability(): void
    {
        $plus = $this->subscribed('premium_plus');

        $this->assertSame('available', Entitlements::state($plus, 'chapter_summaries'));

        Config::set('ai.summaries.enabled', false);
        $this->assertSame('coming_soon', Entitlements::state($plus, 'chapter_summaries'));
        $this->assertSame('coming_soon', Entitlements::state($plus, 'ai_audiobooks'));
    }

    public function test_chapter_summary_is_generated_once_and_then_served_from_cache(): void
    {
        $book = $this->work();
        $this->chapter($book, 1, 'Ana encuentra una carta escondida en la biblioteca de su abuelo.');
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $first = $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertOk()
            ->assertJsonPath('status', 'ready');
        $second = $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])->assertOk();

        $this->assertSame($first->json('summary'), $second->json('summary'));
        $this->assertCount(1, $this->provider->calls);
        $this->assertStringContainsString('<texto>', $this->provider->calls[0]['content']);
        $this->assertStringContainsString('Ana encuentra una carta', $this->provider->calls[0]['content']);
    }

    public function test_edited_chapter_gets_a_new_summary(): void
    {
        $book = $this->work();
        $chapter = $this->chapter($book, 1, 'Primera versión del capítulo.');
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])->assertOk();
        $chapter->update(['body' => 'Segunda versión, con un final distinto.']);
        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])->assertOk();

        $this->assertCount(2, $this->provider->calls);
        $this->assertStringContainsString('Segunda versión', $this->provider->calls[1]['content']);
    }

    public function test_author_can_disable_summaries(): void
    {
        $book = $this->work(['allow_ai_summaries' => false]);
        $this->chapter($book, 1);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertForbidden()
            ->assertJsonPath('code', 'summaries_disabled_by_author');
        $this->assertSame([], $this->provider->calls);
    }

    public function test_chapter_without_text_cannot_be_summarized(): void
    {
        $book = $this->work();
        $this->chapter($book, 1, null, ['file_type' => 'pdf', 'file_url' => 'https://example.com/c1.pdf']);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'chapter_without_text');
    }

    public function test_recap_reuses_chapter_summaries(): void
    {
        $book = $this->work();
        foreach ([1, 2, 3] as $n) {
            $this->chapter($book, $n, "Texto del capítulo {$n} con su propia trama.");
        }
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/2/summary", ['scope' => 'chapter'])->assertOk();
        $this->assertCount(1, $this->provider->calls);

        $recap = $this->postJson("/api/books/{$book->slug}/chapters/3/summary", ['scope' => 'recap'])
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('kind', AiSummary::KIND_CHAPTER_RECAP);

        $this->assertCount(4, $this->provider->calls);
        $this->assertStringContainsString('Capítulo 1', $this->provider->calls[3]['content']);
        $this->assertStringContainsString('Capítulo 3', $this->provider->calls[3]['content']);

        $this->postJson("/api/books/{$book->slug}/chapters/3/summary", ['scope' => 'recap'])
            ->assertOk()
            ->assertJsonPath('summary', $recap->json('summary'));
        $this->assertCount(4, $this->provider->calls);
    }

    public function test_recap_builds_on_the_previous_recap_and_sends_only_new_chapters(): void
    {
        $book = $this->work();
        foreach ([1, 2, 3] as $n) {
            $this->chapter($book, $n, "Texto del capítulo {$n} con su propia trama.");
        }
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/2/summary", ['scope' => 'recap'])->assertOk()->assertJsonPath('status', 'ready');
        $this->assertCount(3, $this->provider->calls);

        $this->postJson("/api/books/{$book->slug}/chapters/3/summary", ['scope' => 'recap'])->assertOk()->assertJsonPath('status', 'ready');

        $this->assertCount(5, $this->provider->calls);
        $rolling = $this->provider->calls[4];
        $this->assertStringContainsString('resumen actualizado', $rolling['instructions']);
        $this->assertStringContainsString('Resumen de la historia hasta ahora', $rolling['content']);
        $this->assertStringContainsString('Capítulo 3', $rolling['content']);
        $this->assertStringNotContainsString('Capítulo 1', $rolling['content']);
    }

    public function test_recap_is_rebuilt_in_full_at_anchor_points(): void
    {
        Config::set('ai.summaries.recap_anchor_every', 3);
        $book = $this->work();
        foreach ([1, 2, 3] as $n) {
            $this->chapter($book, $n, "Texto del capítulo {$n} con su propia trama.");
        }
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/2/summary", ['scope' => 'recap'])->assertOk();
        $this->postJson("/api/books/{$book->slug}/chapters/3/summary", ['scope' => 'recap'])->assertOk();

        $this->assertCount(5, $this->provider->calls);
        $full = $this->provider->calls[4];
        $this->assertStringNotContainsString('resumen actualizado', $full['instructions']);
        $this->assertStringContainsString('Capítulo 1', $full['content']);
    }

    public function test_editing_an_earlier_chapter_rebuilds_the_recap_from_scratch(): void
    {
        $book = $this->work();
        $first = $this->chapter($book, 1, 'Texto del capítulo 1 con su propia trama.');
        $this->chapter($book, 2, 'Texto del capítulo 2 con su propia trama.');
        $this->chapter($book, 3, 'Texto del capítulo 3 con su propia trama.');
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/2/summary", ['scope' => 'recap'])->assertOk();
        $this->travel(5)->seconds();
        $first->update(['body' => 'El capítulo 1 fue reescrito por completo.']);
        $this->postJson("/api/books/{$book->slug}/chapters/3/summary", ['scope' => 'recap'])->assertOk()->assertJsonPath('status', 'ready');

        $last = end($this->provider->calls);
        $this->assertStringNotContainsString('resumen actualizado', $last['instructions']);
        $this->assertStringContainsString('Capítulo 1', $last['content']);
    }

    public function test_epub_recap_builds_on_the_previous_recap(): void
    {
        Storage::fake('public');
        $book = $this->work(['work_format' => null, 'file_type' => 'epub', 'file_path' => 'books/saga.epub', 'file_size' => 4096]);
        Storage::disk('public')->put('books/saga.epub', $this->epub([
            'El narrador recuerda el pueblo donde creció y la casa junto al río. '.str_repeat('Recuerdos del verano. ', 8),
            'Llega una tormenta y la familia se refugia en el molino abandonado. '.str_repeat('La lluvia no cesa. ', 8),
            'Al amanecer descubren que el río cambió de cauce durante la noche. '.str_repeat('El barro lo cubre todo. ', 8),
        ]));
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/epub-summary", ['scope' => 'recap', 'index' => 1])->assertOk()->assertJsonPath('status', 'ready');
        $this->assertCount(3, $this->provider->calls);

        $this->postJson("/api/books/{$book->slug}/epub-summary", ['scope' => 'recap', 'index' => 2])->assertOk()->assertJsonPath('status', 'ready');

        $this->assertCount(5, $this->provider->calls);
        $this->assertStringContainsString('cambió de cauce', $this->provider->calls[3]['content']);
        $this->assertStringContainsString('resumen actualizado', $this->provider->calls[4]['instructions']);
        $this->assertStringContainsString('Resumen de la historia hasta ahora', $this->provider->calls[4]['content']);
    }

    public function test_long_chapter_is_summarized_in_parts_and_merged(): void
    {
        Config::set('ai.summaries.chunk_chars', 10000);
        $book = $this->work();
        $paragraph = str_repeat('La caravana avanza por el desierto bajo un sol implacable. ', 40);
        $this->chapter($book, 1, implode("\n\n", array_fill(0, 10, $paragraph)));
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertOk()
            ->assertJsonPath('status', 'ready');

        $this->assertCount(4, $this->provider->calls);
        $this->assertStringContainsString('fragmento', $this->provider->calls[0]['instructions']);
        $this->assertStringContainsString('resúmenes parciales', $this->provider->calls[3]['instructions']);
        $this->assertSame(4 * 100, AiSummary::first()->input_tokens);
    }

    public function test_provider_failure_is_reported_without_a_server_error(): void
    {
        $this->provider->failWith = new SummaryException('El proveedor de IA no respondió.', transient: true);
        $book = $this->work();
        $this->chapter($book, 1);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        $this->assertSame(AiSummary::STATUS_FAILED, AiSummary::first()->status);
    }

    public function test_daily_limit_applies_to_new_summaries_only(): void
    {
        Config::set('ai.summaries.daily_requests_per_user', 1);
        $book = $this->work();
        $this->chapter($book, 1);
        $this->chapter($book, 2);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])->assertOk();
        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])->assertOk();
        $this->postJson("/api/books/{$book->slug}/chapters/2/summary", ['scope' => 'chapter'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'daily_limit');
    }

    public function test_epub_section_and_recap_summaries(): void
    {
        Storage::fake('public');
        $book = $this->work(['work_format' => null, 'file_type' => 'epub', 'file_path' => 'books/libro.epub', 'file_size' => 2048]);
        Storage::disk('public')->put('books/libro.epub', $this->epub([
            'El narrador recuerda el pueblo donde creció y la casa junto al río. '.str_repeat('Recuerdos del verano. ', 8),
            'Llega una tormenta y la familia se refugia en el molino abandonado. '.str_repeat('La lluvia no cesa. ', 8),
        ]));
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/epub-summary", ['scope' => 'chapter', 'index' => 1])
            ->assertOk()
            ->assertJsonPath('status', 'ready');
        $this->assertStringContainsString('tormenta', $this->provider->calls[0]['content']);

        $this->postJson("/api/books/{$book->slug}/epub-summary", ['scope' => 'recap', 'index' => 1])
            ->assertOk()
            ->assertJsonPath('kind', AiSummary::KIND_SECTION_RECAP);

        $this->assertCount(3, $this->provider->calls);
        $this->assertStringContainsString('pueblo', $this->provider->calls[1]['content']);
    }

    public function test_creator_can_toggle_summaries_on_their_work(): void
    {
        $creator = User::factory()->create();
        $book = $this->work(['creator_id' => $creator->id]);
        Sanctum::actingAs($creator);

        $this->patchJson("/api/me/works/{$book->id}", ['allow_ai_summaries' => false])->assertOk();

        $this->assertFalse($book->fresh()->allow_ai_summaries);
    }

    private function work(array $attrs = []): Book
    {
        return Book::factory()->create(array_merge([
            'is_published' => true,
            'is_hidden' => false,
            'access_type' => 'free',
            'work_format' => 'serie',
            'file_url' => null,
            'file_path' => null,
            'author_id' => Author::factory(),
        ], $attrs));
    }

    private function chapter(Book $book, int $number, ?string $body = 'Un capítulo con texto suficiente para resumir.', array $attrs = []): Chapter
    {
        return Chapter::create(array_merge([
            'book_id' => $book->id,
            'number' => $number,
            'title' => "Capítulo {$number}",
            'body' => $body,
            'position' => $number,
            'is_published' => true,
            'coin_price' => 0,
        ], $attrs));
    }

    private function subscribed(string $plan): User
    {
        $user = User::factory()->create();
        Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        return $user;
    }

    /**
     * @param  list<string>  $sections
     */
    private function epub(array $sections): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'epub');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');

        $manifest = '';
        $spine = '';
        foreach ($sections as $i => $text) {
            $manifest .= "<item id=\"s{$i}\" href=\"s{$i}.xhtml\" media-type=\"application/xhtml+xml\"/>";
            $spine .= "<itemref idref=\"s{$i}\"/>";
            $zip->addFromString("OEBPS/s{$i}.xhtml", "<?xml version=\"1.0\" encoding=\"utf-8\"?><html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>S{$i}</title></head><body><p>{$text}</p></body></html>");
        }

        $zip->addFromString('OEBPS/content.opf', "<?xml version=\"1.0\"?><package xmlns=\"http://www.idpf.org/2007/opf\" version=\"3.0\" unique-identifier=\"id\"><metadata xmlns:dc=\"http://purl.org/dc/elements/1.1/\"><dc:identifier id=\"id\">test</dc:identifier><dc:title>Libro</dc:title><dc:language>es</dc:language></metadata><manifest>{$manifest}</manifest><spine>{$spine}</spine></package>");
        $zip->close();

        $bytes = file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}

final class FakeSummaryProvider implements SummaryProvider
{
    /** @var list<array{instructions:string,content:string}> */
    public array $calls = [];

    public ?\Throwable $failWith = null;

    public function name(): string
    {
        return 'fake';
    }

    public function summarize(string $instructions, string $content): SummaryResult
    {
        $this->calls[] = ['instructions' => $instructions, 'content' => $content];

        if ($this->failWith) {
            throw $this->failWith;
        }

        return new SummaryResult('Resumen de prueba #'.count($this->calls).'.', 'claude-haiku-5-5', 100, 20);
    }
}
