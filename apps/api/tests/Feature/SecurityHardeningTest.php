<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\User;
use App\Services\BookMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['reader', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_financial_mutations_require_super_admin_but_admin_reads_remain_available(): void
    {
        $target = User::factory()->create(['creator_level' => 'none']);

        $this->patchJson("/api/admin/users/{$target->id}/creator-tier", ['level' => 'featured'])
            ->assertUnauthorized();
        $this->putJson('/api/admin/monetization/settings', [
            'settings' => ['rewards.daily_cap' => 20],
        ])->assertUnauthorized();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/monetization/settings')->assertOk();
        $this->patchJson("/api/admin/users/{$target->id}/creator-tier", ['level' => 'featured'])
            ->assertForbidden();
        $this->putJson('/api/admin/monetization/settings', [
            'settings' => ['rewards.daily_cap' => 20],
        ])->assertForbidden();
        $this->postJson('/api/admin/coin-packages', [
            'name' => 'No autorizado',
            'coins' => 100,
            'price_usd' => 1,
        ])->assertForbidden();
        $this->postJson('/api/admin/creator-fund/run', ['month' => '2026-01'])
            ->assertForbidden();

        $this->assertSame('none', $target->fresh()->creator_level);
    }

    public function test_super_admin_settings_reject_unknown_or_economically_invalid_values(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super_admin');
        Sanctum::actingAs($superAdmin);

        $this->putJson('/api/admin/monetization/settings', [
            'settings' => ['creator.coin_to_usd' => 0],
        ])->assertUnprocessable();

        $this->putJson('/api/admin/monetization/settings', [
            'settings' => ['unknown.setting' => 1],
        ])->assertUnprocessable();

        $this->postJson('/api/admin/creator-fund/run', ['month' => '2026-99'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['month']);
    }

    public function test_chapter_files_require_a_short_lived_signature_after_access_is_granted(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('chapters/free.pdf', '%PDF-1.4 test');

        $book = $this->book();
        $chapter = Chapter::create([
            'book_id' => $book->id,
            'number' => 1,
            'position' => 1,
            'title' => 'Capítulo gratuito',
            'body' => null,
            'file_path' => 'chapters/free.pdf',
            'file_type' => 'pdf',
            'is_published' => true,
            'coin_price' => 0,
        ]);

        $this->get("/api/chapters/{$chapter->id}/file-proxy")->assertForbidden();

        $response = $this->getJson("/api/books/{$book->slug}/chapters/1")
            ->assertOk();
        $signedUrl = $response->json('data.file_url');

        $this->assertIsString($signedUrl);
        $fileResponse = $this->get($signedUrl)->assertOk();
        $cacheControl = (string) $fileResponse->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $fileResponse->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_signed_book_file_is_never_publicly_cacheable_or_cors_readable(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('books/protected.epub', 'PK protected epub');
        Storage::disk('public')->put('books/free.epub', 'PK free epub');

        $signed = fn (Book $b) => URL::temporarySignedRoute('books.file-proxy.signed', now()->addMinute(), [
            'book' => $b->slug,
            'v' => app(\App\Services\BookAccessPolicy::class)->fileFingerprint($b),
        ]);

        // Un libro DE PAGO NO se sirve por la ruta pública firmada: eso permitiría
        // compartir una URL y saltarse el paywall. Debe ir por la ruta privada
        // autenticada → aquí 403 (bypass económico cerrado).
        $paid = $this->book([
            'slug' => 'protected-file', 'access_type' => 'paid',
            'file_path' => 'books/protected.epub', 'file_type' => 'epub',
            'is_published' => true, 'is_hidden' => false,
        ]);
        $this->get($signed($paid))->assertForbidden();

        // Un libro FREE con un capítulo de pago tampoco es público → 403 (el atajo
        // access_type=free ya no basta).
        $freemium = $this->book([
            'slug' => 'freemium-file', 'access_type' => 'free',
            'file_path' => 'books/free.epub', 'file_type' => 'epub',
            'is_published' => true, 'is_hidden' => false,
        ]);
        Chapter::create(['book_id' => $freemium->id, 'number' => 1, 'title' => 'c', 'body' => 'x', 'position' => 1, 'is_published' => true, 'coin_price' => 10]);
        $this->get($signed($freemium))->assertForbidden();

        // Un libro FREE con early access vigente (aunque el precio sea 0) → 403.
        $early = $this->book([
            'slug' => 'early-file', 'access_type' => 'free',
            'file_path' => 'books/free.epub', 'file_type' => 'epub',
            'is_published' => true, 'is_hidden' => false,
        ]);
        Chapter::create(['book_id' => $early->id, 'number' => 1, 'title' => 'c', 'body' => 'x', 'position' => 1, 'is_published' => true, 'coin_price' => 0, 'early_access_until' => now()->addDay()]);
        $this->get($signed($early))->assertForbidden();

        // Un archivo REALMENTE público servido por la ruta firmada nunca es cacheable
        // públicamente ni legible por CORS.
        $free = $this->book([
            'slug' => 'free-file', 'access_type' => 'free',
            'file_path' => 'books/free.epub', 'file_type' => 'epub',
            'is_published' => true, 'is_hidden' => false,
        ]);
        $response = $this->get($signed($free))->assertOk();
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $response->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_early_access_file_cannot_be_bypassed_with_the_direct_proxy_route(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('chapters/early.pdf', '%PDF-1.4 test');

        $book = $this->book();
        $chapter = Chapter::create([
            'book_id' => $book->id,
            'number' => 1,
            'position' => 1,
            'title' => 'Acceso anticipado',
            'file_path' => 'chapters/early.pdf',
            'file_type' => 'pdf',
            'is_published' => true,
            'coin_price' => 0,
            'early_access_until' => now()->addDay(),
        ]);

        $this->getJson("/api/books/{$book->slug}/chapters/1")
            ->assertStatus(402)
            ->assertJsonPath('paywall.reason', 'early_access');
        $this->get("/api/chapters/{$chapter->id}/file-proxy")->assertForbidden();
    }

    public function test_signed_proxy_still_rejects_unpublished_chapters(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('chapters/draft.pdf', '%PDF-1.4 test');

        $chapter = Chapter::create([
            'book_id' => $this->book()->id,
            'number' => 2,
            'position' => 2,
            'title' => 'Borrador',
            'file_path' => 'chapters/draft.pdf',
            'file_type' => 'pdf',
            'is_published' => false,
        ]);
        $url = URL::temporarySignedRoute(
            'chapters.file-proxy',
            now()->addMinute(),
            ['chapter' => $chapter->id, 'viewer' => 0],
        );

        $this->get($url)->assertNotFound();
    }

    public function test_external_book_proxy_rejects_internal_urls_without_making_a_request(): void
    {
        Http::preventStrayRequests();
        $book = $this->book([
            'slug' => 'internal-url',
            'file_url' => 'http://127.0.0.1:5432/private',
            'file_type' => 'epub',
        ]);

        $this->getJson("/api/books/{$book->slug}/file-proxy")
            ->assertForbidden()
            ->assertJsonMissing(['url' => $book->file_url]);

        Http::assertNothingSent();
    }

    public function test_password_reset_does_not_reveal_if_an_email_exists(): void
    {
        $this->postJson('/api/auth/reset-password', [
            'email' => 'unknown@example.test',
            'code' => '123456',
            'password' => 'SecurePass123',
            'password_confirmation' => 'SecurePass123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code'])
            ->assertJsonMissingValidationErrors(['email']);
    }

    public function test_resend_webhook_is_not_exposed_without_a_signing_secret(): void
    {
        config(['resend.webhook.secret' => null]);

        $this->postJson('/resend/webhook', ['type' => 'email.delivered'])
            ->assertNotFound();
    }

    public function test_api_root_does_not_disclose_the_runtime_environment(): void
    {
        $this->getJson('/')
            ->assertOk()
            ->assertJsonMissingPath('environment');
    }

    public function test_book_lookup_does_not_expose_or_log_provider_secrets(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->mock(BookMetadataService::class, function ($mock): void {
            $mock->shouldReceive('lookupByIsbn')
                ->once()
                ->andThrow(new RuntimeException('provider_key=secret-value'));
        });
        Log::spy();

        $this->postJson('/api/admin/books/lookup', ['isbn' => '9780306406157'])
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'Error interno al consultar metadata.'])
            ->assertDontSee('secret-value');

        Log::shouldHaveReceived('error')
            ->once()
            ->with('BookLookup failed.', ['exception' => RuntimeException::class]);
    }

    public function test_cors_does_not_allow_wildcard_previews_or_cross_origin_credentials(): void
    {
        $this->assertSame([], config('cors.allowed_origins_patterns'));
        $this->assertFalse(config('cors.supports_credentials'));
        $this->assertNotContains('*', config('cors.allowed_origins'));
    }

    private function book(array $overrides = []): Book
    {
        $author = Author::create([
            'name' => 'Security Author',
            'slug' => 'security-author-'.str()->random(8),
        ]);

        return Book::create(array_merge([
            'author_id' => $author->id,
            'title' => 'Security Book '.str()->random(8),
            'slug' => 'security-book-'.str()->random(8),
            'description' => 'Security test book.',
            'access_type' => 'free',
            'is_published' => true,
            'is_hidden' => false,
            'file_type' => 'epub',
        ], $overrides));
    }
}
