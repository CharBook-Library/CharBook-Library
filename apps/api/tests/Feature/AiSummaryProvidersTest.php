<?php

namespace Tests\Feature;

use App\Contracts\SummaryProvider;
use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Summaries\AnthropicSummaryProvider;
use App\Services\Summaries\CooperativeSummaryProvider;
use App\Services\Summaries\GeminiSummaryProvider;
use App\Services\Summaries\NullSummaryProvider;
use App\Services\Summaries\SummaryException;
use App\Services\Summaries\SummaryResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiSummaryProvidersTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_gemini_sends_the_key_in_a_header_and_reads_the_summary(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->geminiReply('Un resumen claro.', usage: [
            'promptTokenCount' => 120,
            'candidatesTokenCount' => 30,
            'thoughtsTokenCount' => 5,
        ]))]);

        $result = $this->gemini()->summarize('Instrucciones de prueba', '<texto>Hola</texto>');

        $this->assertSame('Un resumen claro.', $result->text);
        $this->assertSame('gemini-3.5-flash-lite', $result->model);
        $this->assertSame(120, $result->inputTokens);
        $this->assertSame(35, $result->outputTokens);
        Http::assertSent(function (Request $request) {
            return $request->url() === self::ENDPOINT
                && ! str_contains($request->url(), 'key=')
                && $request->header('x-goog-api-key') === ['clave-de-prueba']
                && $request['systemInstruction']['parts'][0]['text'] === 'Instrucciones de prueba'
                && $request['contents'][0]['parts'][0]['text'] === '<texto>Hola</texto>'
                && $request['generationConfig']['maxOutputTokens'] === 2048
                && ! isset($request['generationConfig']['thinkingConfig']);
        });
    }

    public function test_gemini_thinking_level_is_sent_only_when_valid(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->geminiReply('Listo.'))]);

        $this->gemini(thinkingLevel: 'minimal')->summarize('i', 'c');
        $this->gemini(thinkingLevel: 'enorme')->summarize('i', 'c');

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null)->all();
        $this->assertSame(['MINIMAL', null], $sent);
    }

    public function test_gemini_blocked_content_is_a_content_refusal(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['promptFeedback' => ['blockReason' => 'SAFETY']])]);

        $error = $this->catchSummaryError(fn () => $this->gemini()->summarize('i', 'c'));

        $this->assertFalse($error->transient);
        $this->assertFalse($error->providerFault);
    }

    public function test_gemini_truncated_or_unsafe_answers_are_rejected(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push($this->geminiReply('A medias', finish: 'MAX_TOKENS'))
            ->push($this->geminiReply('', finish: 'RECITATION'))]);

        $this->assertFalse($this->catchSummaryError(fn () => $this->gemini()->summarize('i', 'c'))->providerFault);
        $this->assertFalse($this->catchSummaryError(fn () => $this->gemini()->summarize('i', 'c'))->providerFault);
    }

    public function test_gemini_quota_errors_are_rate_limited(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED']], 429)]);

        $error = $this->catchSummaryError(fn () => $this->gemini()->summarize('i', 'c'));

        $this->assertTrue($error->transient);
        $this->assertTrue($error->providerFault);
        $this->assertTrue($error->rateLimited);
    }

    public function test_gemini_invalid_key_is_a_configuration_fault(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => [
            'code' => 400,
            'status' => 'INVALID_ARGUMENT',
            'details' => [['reason' => 'API_KEY_INVALID']],
        ]], 400)]);

        $error = $this->catchSummaryError(fn () => $this->gemini()->summarize('i', 'c'));

        $this->assertFalse($error->transient);
        $this->assertTrue($error->providerFault);
    }

    public function test_gemini_retries_a_server_error_once(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(['error' => ['code' => 503]], 503)
            ->push($this->geminiReply('Segundo intento.'))]);

        $this->assertSame('Segundo intento.', $this->gemini()->summarize('i', 'c')->text);
        Http::assertSentCount(2);
    }

    public function test_free_provider_summarizes_catalog_books_without_paying(): void
    {
        [$free, $paid] = [new RecordingSummaryProvider('gemini'), new RecordingSummaryProvider('anthropic')];
        $cooperative = new CooperativeSummaryProvider(free: $free, paid: $paid);

        $result = $cooperative->forBook($this->catalogBook())->summarize('i', 'c');

        $this->assertSame('gemini', $result->model);
        $this->assertCount(1, $free->calls);
        $this->assertCount(0, $paid->calls);
    }

    public function test_creator_works_never_reach_the_free_provider_by_default(): void
    {
        [$free, $paid] = [new RecordingSummaryProvider('gemini'), new RecordingSummaryProvider('anthropic')];
        $cooperative = new CooperativeSummaryProvider(free: $free, paid: $paid);

        $cooperative->forBook($this->creatorWork())->summarize('i', 'c');
        $cooperative->summarize('i', 'c');

        $this->assertCount(0, $free->calls);
        $this->assertCount(2, $paid->calls);
    }

    public function test_scope_all_sends_creator_works_to_the_free_provider(): void
    {
        [$free, $paid] = [new RecordingSummaryProvider('gemini'), new RecordingSummaryProvider('anthropic')];
        $cooperative = new CooperativeSummaryProvider(free: $free, paid: $paid, freeScope: CooperativeSummaryProvider::SCOPE_ALL);

        $cooperative->forBook($this->creatorWork())->summarize('i', 'c');

        $this->assertCount(1, $free->calls);
        $this->assertCount(0, $paid->calls);
    }

    public function test_paid_provider_takes_over_when_the_free_quota_runs_out(): void
    {
        $free = new RecordingSummaryProvider('gemini', new SummaryException('Límite', transient: true, providerFault: true, rateLimited: true));
        $paid = new RecordingSummaryProvider('anthropic');
        $cooperative = (new CooperativeSummaryProvider(free: $free, paid: $paid))->forBook($this->catalogBook());

        $this->assertSame('anthropic', $cooperative->summarize('i', 'c')->model);
        $this->assertSame('anthropic', $cooperative->summarize('i', 'c')->model);

        $this->assertCount(1, $free->calls);
        $this->assertCount(2, $paid->calls);
    }

    public function test_free_provider_returns_after_the_cooldown(): void
    {
        $free = new RecordingSummaryProvider('gemini', new SummaryException('Límite', transient: true, providerFault: true, rateLimited: true));
        $paid = new RecordingSummaryProvider('anthropic');
        $cooperative = (new CooperativeSummaryProvider(free: $free, paid: $paid, cooldownSeconds: 600))->forBook($this->catalogBook());

        $cooperative->summarize('i', 'c');
        $free->failWith = null;
        $this->travel(11)->minutes();

        $this->assertSame('gemini', $cooperative->summarize('i', 'c')->model);
    }

    public function test_content_refusal_falls_back_without_disabling_the_free_provider(): void
    {
        $free = new RecordingSummaryProvider('gemini', new SummaryException('No quiso resumir'));
        $paid = new RecordingSummaryProvider('anthropic');
        $cooperative = (new CooperativeSummaryProvider(free: $free, paid: $paid))->forBook($this->catalogBook());

        $cooperative->summarize('i', 'c');
        $cooperative->summarize('i', 'c');

        $this->assertCount(2, $free->calls);
        $this->assertCount(2, $paid->calls);
    }

    public function test_paid_daily_budget_is_respected(): void
    {
        $paid = new RecordingSummaryProvider('anthropic');
        $cooperative = (new CooperativeSummaryProvider(free: null, paid: $paid, paidDailyTokens: 100))->forBook($this->creatorWork());

        $cooperative->summarize('i', 'c');
        $error = $this->catchSummaryError(fn () => $cooperative->summarize('i', 'c'));

        $this->assertCount(1, $paid->calls);
        $this->assertFalse($error->transient);
        $this->assertStringContainsString('límite diario', $error->getMessage());
    }

    public function test_both_providers_down_is_retried_later(): void
    {
        $down = fn (string $name) => new RecordingSummaryProvider($name, new SummaryException('Caído', transient: true, providerFault: true));
        $cooperative = (new CooperativeSummaryProvider(free: $down('gemini'), paid: $down('anthropic')))->forBook($this->catalogBook());

        $this->assertTrue($this->catchSummaryError(fn () => $cooperative->summarize('i', 'c'))->transient);
    }

    public function test_container_builds_the_configured_provider(): void
    {
        Config::set('ai.summaries.provider', 'cooperative');
        Config::set('ai.providers.gemini.key', 'clave-de-prueba');
        $this->app->forgetInstance(SummaryProvider::class);
        $this->assertInstanceOf(CooperativeSummaryProvider::class, app(SummaryProvider::class));

        Config::set('ai.providers.gemini.key', '');
        $this->app->forgetInstance(SummaryProvider::class);
        $this->assertInstanceOf(NullSummaryProvider::class, app(SummaryProvider::class));

        Config::set('ai.summaries.provider', 'anthropic');
        Config::set('ai.providers.anthropic.key', 'clave-de-prueba');
        $this->app->forgetInstance(SummaryProvider::class);
        $this->assertInstanceOf(AnthropicSummaryProvider::class, app(SummaryProvider::class));
    }

    public function test_reader_gets_a_free_gemini_summary_for_a_catalog_book(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->geminiReply('Resumen hecho por Gemini.'))]);
        $paid = new RecordingSummaryProvider('anthropic');
        $this->useCooperative($paid);
        $book = $this->catalogBook();
        $this->chapterFor($book);
        Sanctum::actingAs($this->plus());

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('summary', 'Resumen hecho por Gemini.');

        Http::assertSentCount(1);
        $this->assertCount(0, $paid->calls);
    }

    public function test_reader_gets_a_paid_summary_for_a_creator_work(): void
    {
        Http::fake();
        $paid = new RecordingSummaryProvider('anthropic');
        $this->useCooperative($paid);
        $book = $this->creatorWork();
        $this->chapterFor($book);
        Sanctum::actingAs($this->plus());

        $this->postJson("/api/books/{$book->slug}/chapters/1/summary", ['scope' => 'chapter'])
            ->assertOk()
            ->assertJsonPath('status', 'ready');

        Http::assertNothingSent();
        $this->assertCount(1, $paid->calls);
    }

    private function useCooperative(SummaryProvider $paid): void
    {
        Config::set('ai.summaries.enabled', true);
        $this->app->instance(SummaryProvider::class, new CooperativeSummaryProvider(free: $this->gemini(), paid: $paid));
    }

    private function gemini(?string $thinkingLevel = null): GeminiSummaryProvider
    {
        return new GeminiSummaryProvider(
            apiKey: 'clave-de-prueba',
            model: 'gemini-3.5-flash-lite',
            maxOutputTokens: 2048,
            thinkingLevel: $thinkingLevel,
            retryDelayMs: 0,
        );
    }

    private function geminiReply(string $text, string $finish = 'STOP', array $usage = []): array
    {
        return [
            'candidates' => [[
                'content' => ['role' => 'model', 'parts' => $text === '' ? [] : [['text' => $text]]],
                'finishReason' => $finish,
            ]],
            'usageMetadata' => $usage + ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
            'modelVersion' => 'gemini-3.5-flash-lite',
        ];
    }

    private function catchSummaryError(callable $call): SummaryException
    {
        try {
            $call();
        } catch (SummaryException $e) {
            return $e;
        }

        $this->fail('Se esperaba una SummaryException.');
    }

    private function catalogBook(): Book
    {
        return Book::factory()->create([
            'is_published' => true,
            'is_hidden' => false,
            'access_type' => 'free',
            'is_original' => false,
            'creator_id' => null,
            'work_format' => 'serie',
            'file_url' => null,
            'file_path' => null,
            'author_id' => Author::factory(),
        ]);
    }

    private function creatorWork(): Book
    {
        return Book::factory()->create([
            'is_published' => true,
            'is_hidden' => false,
            'access_type' => 'free',
            'is_original' => true,
            'creator_id' => User::factory()->create()->id,
            'work_format' => 'serie',
            'file_url' => null,
            'file_path' => null,
            'author_id' => Author::factory(),
        ]);
    }

    private function chapterFor(Book $book): Chapter
    {
        return Chapter::create([
            'book_id' => $book->id,
            'number' => 1,
            'title' => 'Capítulo 1',
            'body' => 'Un capítulo con texto suficiente para resumir.',
            'position' => 1,
            'is_published' => true,
            'coin_price' => 0,
        ]);
    }

    private function plus(): User
    {
        $user = User::factory()->create();
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        return $user;
    }
}

final class RecordingSummaryProvider implements SummaryProvider
{
    /** @var list<array{instructions:string,content:string}> */
    public array $calls = [];

    public function __construct(private readonly string $label, public ?\Throwable $failWith = null) {}

    public function name(): string
    {
        return $this->label;
    }

    public function summarize(string $instructions, string $content): SummaryResult
    {
        $this->calls[] = ['instructions' => $instructions, 'content' => $content];

        if ($this->failWith) {
            throw $this->failWith;
        }

        return new SummaryResult('Resumen de '.$this->label.'.', $this->label, 80, 40);
    }
}
