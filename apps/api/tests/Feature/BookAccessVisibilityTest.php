<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\ComicPage;
use App\Models\Subscription;
use App\Models\Unlock;
use App\Models\User;
use App\Services\BookAccessPolicy;
use App\Services\UnlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Acceso al ARCHIVO COMPLETO: visibilidad + economía canónica (delegada en
 * UnlockService) + entrega revocable ligada al destinatario. Un libro con cualquier
 * contenido protegido (pago, early access, fuera del tramo gratuito, Unlimited) no
 * puede descargarse gratuitamente ni por una URL pública o compartida.
 */
class BookAccessVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['creator', 'super_admin', 'moderator'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        Storage::fake('public');
        Storage::fake('r2_books');
    }

    // ─────────────── helpers ───────────────

    private function book(array $attrs = []): Book
    {
        return Book::factory()->create(array_merge([
            'is_published' => true,
            'is_hidden' => false,
            'access_type' => 'free',
            'in_unlimited_catalog' => false,
            'file_url' => null,
            'file_path' => 'books/'.bin2hex(random_bytes(6)).'.epub',
            'file_type' => 'epub',
            'file_size' => 1234,
            'author_id' => Author::factory(),
        ], $attrs));
    }

    /** Libro con su archivo presente en el disco público. */
    private function localBook(array $attrs = []): Book
    {
        $book = $this->book($attrs);
        Storage::disk('public')->put($book->file_path, 'EPUBDATA');

        return $book;
    }

    private function paidChapter(Book $book, int $n = 1, array $attrs = []): Chapter
    {
        return Chapter::create(array_merge([
            'book_id' => $book->id,
            'number' => $n,
            'title' => "Cap {$n}",
            'body' => 'x',
            'position' => $n,
            'is_published' => true,
            'coin_price' => 10,
        ], $attrs));
    }

    private function unlockChapter(User $user, Book $book, Chapter $chapter): void
    {
        Unlock::create(['user_id' => $user->id, 'book_id' => $book->id, 'chapter_id' => $chapter->id]);
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->assignRole('super_admin');

        return $u;
    }

    /** Suscripción REAL vigente (fuente única del plan). */
    private function activeSub(User $user, string $plan = 'premium_plus'): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);
    }

    private function fingerprint(Book $book): string
    {
        return app(BookAccessPolicy::class)->fileFingerprint($book);
    }

    private function privateUrlWith(Book $book, mixed $u): string
    {
        return URL::temporarySignedRoute('books.file-proxy.private', now()->addMinutes(15), [
            'book' => $book->slug,
            'u' => $u,
            'v' => $this->fingerprint($book),
        ]);
    }

    // ═══════════════ Gates de visibilidad (secure-file) ═══════════════

    public function test_hidden_draft_soft_deleted_are_404_for_general_user(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $hidden = $this->localBook(['is_hidden' => true]);
        $draft = $this->localBook(['is_published' => false]);
        $deleted = $this->localBook();
        $deleted->delete();

        $this->getJson("/api/books/{$hidden->slug}/secure-file")->assertNotFound();
        $this->getJson("/api/books/{$draft->slug}/secure-file")->assertNotFound();
        $this->getJson("/api/books/{$deleted->slug}/secure-file")->assertNotFound();
        $this->getJson('/api/books/no-existe/secure-file')->assertNotFound();
    }

    public function test_owner_and_admin_of_hidden_book_keep_access(): void
    {
        $owner = User::factory()->create();
        $book = $this->localBook(['is_hidden' => true, 'creator_id' => $owner->id]);

        Sanctum::actingAs($owner);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->assertJsonStructure(['url', 'expires_in']);

        Sanctum::actingAs($this->admin());
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();
    }

    // ═══════════════ Economía del archivo completo ═══════════════

    public function test_free_book_without_protection_uses_public_route_and_is_anonymous(): void
    {
        $book = $this->localBook(); // free, sin capítulos

        Sanctum::actingAs(User::factory()->create());
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->assertStringContainsString('file-proxy-signed', $url);

        // Sin sesión: la ruta pública firmada sirve el archivo.
        $this->get($url)->assertOk();
    }

    public function test_free_book_with_paid_chapter_is_not_publicly_downloadable(): void
    {
        $user = User::factory()->create();
        $book = $this->localBook(); // access_type=free
        $ch = $this->paidChapter($book); // coin_price>0 → protegido

        // El atajo access_type=free ya no basta: sin unlock → 403.
        Sanctum::actingAs($user);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();

        // Con unlock completo → ruta PRIVADA (no pública).
        $this->unlockChapter($user, $book, $ch);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->assertStringContainsString('file-proxy-private', $url);
        $this->get($url)->assertOk();
    }

    public function test_free_book_with_active_early_access_zero_price_is_not_public(): void
    {
        $book = $this->localBook();
        $this->paidChapter($book, 1, ['coin_price' => 0, 'early_access_until' => now()->addDay()]);

        Sanctum::actingAs(User::factory()->create());
        // early access vigente → contenido protegido → 403 (sin derecho).
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();
    }

    public function test_expired_early_access_without_other_protection_is_public(): void
    {
        $book = $this->localBook();
        $this->paidChapter($book, 1, ['coin_price' => 0, 'early_access_until' => now()->subDay()]);

        Sanctum::actingAs(User::factory()->create());
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->assertStringContainsString('file-proxy-signed', $url);
    }

    public function test_free_chapters_range_defines_protection(): void
    {
        // free_chapters=2: capítulo 1 y 2 gratis; el 3 de pago → protegido.
        $book = $this->localBook(['monetization' => ['free_chapters' => 2]]);
        $this->paidChapter($book, 1, ['coin_price' => 5]); // dentro del tramo → libre
        $this->paidChapter($book, 2, ['coin_price' => 5]); // dentro del tramo → libre
        $this->paidChapter($book, 3, ['coin_price' => 5]); // fuera → protegido

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();
    }

    public function test_multiple_protected_chapters_require_full_unlock(): void
    {
        $user = User::factory()->create();
        $book = $this->localBook();
        $c1 = $this->paidChapter($book, 1);
        $c2 = $this->paidChapter($book, 2);

        Sanctum::actingAs($user);
        // Desbloqueo parcial → 403.
        $this->unlockChapter($user, $book, $c1);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();

        // Desbloqueo completo → permitido (ruta privada).
        $this->unlockChapter($user, $book, $c2);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();
    }

    public function test_premium_plus_only_grants_unlimited_catalog(): void
    {
        $user = User::factory()->create();
        $this->activeSub($user, 'premium_plus');
        Sanctum::actingAs($user);

        // Libro en catálogo ilimitado → permitido.
        $unlimited = $this->localBook(['access_type' => 'premium', 'in_unlimited_catalog' => true]);
        $this->paidChapter($unlimited);
        $url = $this->getJson("/api/books/{$unlimited->slug}/secure-file")->assertOk()->json('url');
        $this->assertStringContainsString('file-proxy-private', $url);

        // Libro FUERA del catálogo ilimitado → denegado (aunque Premium Plus lea capítulos).
        $outside = $this->localBook(['access_type' => 'premium', 'in_unlimited_catalog' => false]);
        $this->paidChapter($outside);
        $this->getJson("/api/books/{$outside->slug}/secure-file")->assertForbidden();
    }

    public function test_premium_plus_expiry_revokes_full_file(): void
    {
        $user = User::factory()->create();
        $this->activeSub($user, 'premium_plus');
        $book = $this->localBook(['access_type' => 'premium', 'in_unlimited_catalog' => true]);
        $this->paidChapter($book);

        Sanctum::actingAs($user);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        // Suscripción cancelada antes de reutilizar la URL → 403 (re-check en vivo).
        // El caché subscription_tier stale en premium_plus NO puede revivir el acceso.
        Subscription::where('user_id', $user->id)->update(['status' => 'canceled']);
        $user->update(['subscription_tier' => 'premium_plus']);
        $this->get($url)->assertForbidden();
    }

    public function test_stale_subscription_tier_cannot_revive_expired_file_access(): void
    {
        // Suscripción REAL vencida + caché subscription_tier stale en premium_plus:
        // el archivo del catálogo ilimitado NO se concede (fail-closed).
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->activeSub($user, 'premium_plus')->update(['current_period_end' => now()->subDay()]);
        $book = $this->localBook(['access_type' => 'premium', 'in_unlimited_catalog' => true]);
        $this->paidChapter($book);

        Sanctum::actingAs($user);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();
    }

    public function test_null_period_end_subscription_does_not_grant_file_access(): void
    {
        // Fila active pero current_period_end NULL (sin señal de acceso indefinido):
        // el archivo del catálogo ilimitado NO se concede.
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->activeSub($user, 'premium_plus')->update(['current_period_end' => null]);
        $book = $this->localBook(['access_type' => 'premium', 'in_unlimited_catalog' => true]);
        $this->paidChapter($book);

        Sanctum::actingAs($user);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();
    }

    public function test_private_url_revoked_when_period_end_set_to_null(): void
    {
        // URL privada emitida con suscripción válida; si la fila pierde su fecha
        // (cpe → NULL), el re-check en vivo del fileProxy devuelve 403. El caché
        // subscription_tier stale no la rescata.
        $user = User::factory()->create();
        $sub = $this->activeSub($user, 'premium_plus');
        $book = $this->localBook(['access_type' => 'premium', 'in_unlimited_catalog' => true]);
        $this->paidChapter($book);

        Sanctum::actingAs($user);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        $sub->update(['current_period_end' => null]);
        $user->update(['subscription_tier' => 'premium_plus']);
        $this->get($url)->assertForbidden();
    }

    // ═══════════════ Integridad de Unlock ═══════════════

    public function test_unlock_integrity_wrong_user_or_chapter_does_not_count(): void
    {
        // unique(user_id, chapter_id) impide dos filas del mismo capítulo para un
        // usuario; la integridad de book_id la garantiza además el filtro
        // ->where('book_id') de unlockedIds. Aquí probamos user_id y pertenencia.
        $user = User::factory()->create();
        $other = User::factory()->create();
        $book = $this->localBook();
        $ch = $this->paidChapter($book);
        $otherBook = $this->localBook();
        $foreignChapter = $this->paidChapter($otherBook, 1);

        // Unlock de OTRO usuario para el mismo capítulo → no cuenta para $user.
        $this->unlockChapter($other, $book, $ch);
        // Unlock de $user para un capítulo de OTRO libro → no cuenta para $book.
        $this->unlockChapter($user, $otherBook, $foreignChapter);

        Sanctum::actingAs($user);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();

        // Unlock correcto (user+book+chapter) → permitido.
        $this->unlockChapter($user, $book, $ch);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();
    }

    // ═══════════════ Ruta privada: destinatario, copia, revocación ═══════════════

    public function test_private_url_roundtrip_and_recipient_binding(): void
    {
        $owner = User::factory()->create();
        $book = $this->localBook(['is_hidden' => true, 'creator_id' => $owner->id]);

        Sanctum::actingAs($owner);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk(); // propietario descarga

        // Otro usuario autenticado copia la URL → 403 (destinatario 'u' no coincide).
        Sanctum::actingAs(User::factory()->create());
        $this->get($url)->assertForbidden();
    }

    public function test_private_url_requires_authentication(): void
    {
        $book = $this->localBook(['is_hidden' => true]);
        $url = $this->privateUrlWith($book, 1);

        // Firma válida pero sin sesión → 401 (middleware auth:sanctum).
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_entitlement_revoked_after_url_issued_denies_download(): void
    {
        $user = User::factory()->create();
        $book = $this->localBook();
        $ch = $this->paidChapter($book);
        $this->unlockChapter($user, $book, $ch);

        Sanctum::actingAs($user);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        Unlock::where('user_id', $user->id)->delete();
        $this->get($url)->assertForbidden();
    }

    public function test_recipient_u_strict_validation(): void
    {
        $owner = User::factory()->create();
        $book = $this->localBook(['is_hidden' => true, 'creator_id' => $owner->id]);
        Sanctum::actingAs($owner);

        // Correcto → 200 (owner bypass; 'u' coincide).
        $this->get($this->privateUrlWith($book, $owner->id))->assertOk();

        // Formatos inválidos → 403. Se valida el valor CRUDO (antes de TrimStrings), así
        // que TAMBIÉN el id propio con espacios se rechaza (representación no canónica).
        $bad = [[$owner->id], '0'.$owner->id, ' '.$owner->id.' ', '+'.$owner->id, '1e0', $owner->id.'.0', '', '999999999999999999999', $owner->id + 7];
        foreach ($bad as $u) {
            $this->assertSame(
                403,
                $this->get($this->privateUrlWith($book, $u))->getStatusCode(),
                'u='.json_encode($u).' debe ser rechazado.'
            );
        }

        // 'u' omitido → 403.
        $noU = URL::temporarySignedRoute('books.file-proxy.private', now()->addMinutes(15), [
            'book' => $book->slug, 'v' => $this->fingerprint($book),
        ]);
        $this->get($noU)->assertForbidden();
    }

    // ═══════════════ Rutas públicas: nunca contenido protegido ═══════════════

    public function test_crafted_public_url_never_serves_protected_content(): void
    {
        // Premium.
        $premium = $this->localBook(['access_type' => 'premium']);
        $this->get(URL::temporarySignedRoute('books.file-proxy.signed', now()->addMinutes(15), [
            'book' => $premium->slug, 'v' => $this->fingerprint($premium),
        ]))->assertForbidden();

        // Free con capítulo de pago.
        $freemium = $this->localBook();
        $this->paidChapter($freemium);
        $this->get(URL::temporarySignedRoute('books.file-proxy.signed', now()->addMinutes(15), [
            'book' => $freemium->slug, 'v' => $this->fingerprint($freemium),
        ]))->assertForbidden();
    }

    public function test_signed_public_url_revoked_after_moderation(): void
    {
        $book = $this->localBook();
        $url = URL::temporarySignedRoute('books.file-proxy.signed', now()->addMinutes(15), [
            'book' => $book->slug, 'v' => $this->fingerprint($book),
        ]);
        $this->get($url)->assertOk();

        $book->update(['is_hidden' => true]);
        $this->get($url)->assertNotFound();
    }

    // ═══════════════ Existencia del objeto ═══════════════

    public function test_secure_file_denied_when_object_missing(): void
    {
        Sanctum::actingAs(User::factory()->create());
        // file_path configurado pero SIN objeto en disco.
        $book = $this->book(); // no pone el archivo
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertNotFound();
    }

    public function test_file_deleted_after_url_issued_returns_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $book = $this->localBook();
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');

        Storage::disk('public')->delete($book->file_path);
        $this->get($url)->assertNotFound();
    }

    // ═══════════════ Identidad inmutable del archivo (fingerprint) ═══════════════

    public function test_signed_url_revoked_when_file_replaced(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $book = $this->localBook();
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        // Se sustituye el archivo (nuevo path/size) → fingerprint cambia → URL antigua 404.
        Storage::disk('public')->put('books/replaced.epub', 'NUEVO CONTENIDO DISTINTO');
        $book->update(['file_path' => 'books/replaced.epub', 'file_size' => 999999]);
        $this->get($url)->assertNotFound();
    }

    public function test_tampered_fingerprint_breaks_signature(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $book = $this->localBook();
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');

        $tampered = preg_replace('/v=[a-f0-9]+/', 'v=deadbeefdeadbeef', $url);
        $this->get($tampered)->assertForbidden();
    }

    public function test_tampered_signature_and_slug_swap_are_rejected(): void
    {
        $bookA = $this->localBook(['slug' => 'libro-a']);
        $bookB = $this->localBook(['slug' => 'libro-b']);

        $urlA = URL::temporarySignedRoute('books.file-proxy.signed', now()->addMinutes(15), [
            'book' => $bookA->slug, 'v' => $this->fingerprint($bookA),
        ]);

        // Firma alterada → 403.
        $this->get($urlA.'0')->assertForbidden();
        // Reapuntar a otro libro → firma inválida → 403.
        $this->get(str_replace('libro-a', 'libro-b', $urlA))->assertForbidden();
        // (control) sin manipular sirve.
        $this->get($urlA)->assertOk();
    }

    // ═══════════════ Entrega R2 revocable (nunca URL directa) ═══════════════

    public function test_secure_file_never_returns_direct_r2_url(): void
    {
        Config::set('filesystems.disks.r2_books.bucket', 'algun-bucket');
        Sanctum::actingAs(User::factory()->create());
        $book = $this->localBook();

        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->assertStringContainsString('/api/books/', $url);
        $this->assertStringContainsString('file-proxy', $url);
        $this->assertStringNotContainsString('X-Amz-', $url);
    }

    public function test_r2_streamed_file_is_revoked_after_moderation(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $book = $this->book(['file_path' => 'books/only-r2.epub']); // no en public
        Storage::disk('r2_books')->put($book->file_path, 'R2DATA');

        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk(); // Laravel transmite desde R2

        $book->update(['is_hidden' => true]);
        $this->get($url)->assertNotFound();
    }

    public function test_production_r2_errors_never_fall_back_to_public_private_files(): void
    {
        $book = $this->book(['file_path' => 'books/private.epub']);
        $chapter = Chapter::create([
            'book_id' => $book->id,
            'number' => 1,
            'position' => 1,
            'title' => 'Capítulo PDF',
            'file_path' => 'chapters/private.pdf',
            'file_type' => 'pdf',
            'is_published' => true,
        ]);
        $comic = $this->book([
            'title' => 'Cómic privado',
            'slug' => 'comic-privado-r2-outage',
            'work_format' => 'comic',
            'file_path' => null,
            'file_type' => 'epub',
            'file_size' => null,
        ]);
        $page = ComicPage::create([
            'book_id' => $comic->id,
            'image_path' => 'pages/private.png',
            'image_url' => 'https://old.example.test/storage/pages/private.png',
            'position' => 1,
        ]);

        // Una copia pública heredada no debe sustituir al objeto privado R2 en producción.
        Storage::disk('public')->put('books/private.epub', 'PRIVATE EPUB');
        Storage::disk('public')->put('chapters/private.pdf', '%PDF-1.4 PRIVATE');
        Storage::disk('public')->put('pages/private.png', 'PRIVATE COMIC PAGE');

        $this->app->detectEnvironment(static fn () => 'production');
        Config::set([
            'filesystems.disks.r2_books.key' => 'test-key',
            'filesystems.disks.r2_books.secret' => 'test-secret',
            'filesystems.disks.r2_books.bucket' => 'charbook-books',
            'filesystems.disks.r2_books.endpoint' => 'https://account-id.r2.cloudflarestorage.com',
        ]);
        Storage::shouldReceive('disk')
            ->with('r2_books')
            ->zeroOrMoreTimes()
            ->andThrow(new \RuntimeException('Simulated R2 outage'));

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertNotFound();

        $chapterUrl = URL::temporarySignedRoute('chapters.file-proxy', now()->addMinute(), [
            'chapter' => $chapter->id,
            'viewer' => auth()->id() ?? 0,
        ]);
        $this->get($chapterUrl)->assertNotFound();

        $pageUrl = URL::temporarySignedRoute('comic-pages.file-proxy', now()->addMinute(), [
            'page' => $page->id,
            'viewer' => auth()->id() ?? 0,
        ]);
        $this->get($pageUrl)->assertNotFound();
    }

    // ═══════════════ free_chapters: campo canónico (number, no position) ═══════════════

    public function test_free_chapters_uses_number_field_not_position(): void
    {
        // free_chapters=1 → solo el capítulo con NUMBER 1 es gratis (no por position).
        $book = $this->localBook(['monetization' => ['free_chapters' => 1]]);
        $this->paidChapter($book, 1, ['coin_price' => 5, 'position' => 10]);  // number 1 → libre
        $this->paidChapter($book, 10, ['coin_price' => 5, 'position' => 1]);  // number 10 → protegido

        $protectedNumbers = app(UnlockService::class)->protectedChapters($book->fresh())
            ->pluck('number')->sort()->values()->all();
        $this->assertSame([10], $protectedNumbers, 'El campo canónico es number, no position.');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();
    }

    public function test_protected_chapters_are_non_consecutive_and_reorder_independent(): void
    {
        $book = $this->localBook(['monetization' => ['free_chapters' => 3]]);
        $book->refresh();
        $this->paidChapter($book, 1, ['coin_price' => 10, 'position' => 9]);   // number<=3 → libre
        $this->paidChapter($book, 5, ['coin_price' => 0, 'position' => 1]);    // precio 0 → libre
        $c10 = $this->paidChapter($book, 10, ['coin_price' => 10, 'position' => 2]); // pago, >3 → protegido
        $cEarly = $this->paidChapter($book, 2, ['coin_price' => 0, 'position' => 8, 'early_access_until' => now()->addDay()]); // early → protegido

        $protectedIds = app(UnlockService::class)->protectedChapters($book->fresh())
            ->pluck('id')->all();
        // Solo el capítulo de pago fuera del tramo (number 10) y el de early (number 2).
        $this->assertEqualsCanonicalizing([$c10->id, $cEarly->id], $protectedIds);
    }

    // ═══════════════ Capítulos no publicados: fail-closed ═══════════════

    public function test_book_with_unpublished_chapter_is_not_publicly_downloadable(): void
    {
        $book = $this->localBook(); // free, sin capítulos protegidos publicados
        $this->paidChapter($book, 1, ['coin_price' => 0, 'is_published' => false]); // futuro

        Sanctum::actingAs(User::factory()->create());
        // El archivo completo podría contener el capítulo no publicado → fail-closed 403.
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();

        // Propietario conserva acceso (bypass).
        $owner = User::factory()->create();
        $book->update(['creator_id' => $owner->id]);
        Sanctum::actingAs($owner);
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk();
    }

    public function test_unpublished_chapter_denies_even_entitled_user(): void
    {
        $user = User::factory()->create();
        $book = $this->localBook();
        $paid = $this->paidChapter($book, 1, ['coin_price' => 10, 'is_published' => true]);
        $this->paidChapter($book, 2, ['coin_price' => 0, 'is_published' => false]); // no publicado
        $this->unlockChapter($user, $book, $paid);

        Sanctum::actingAs($user);
        // Tiene el capítulo publicado, pero el no publicado dispara fail-closed → 403.
        $this->getJson("/api/books/{$book->slug}/secure-file")->assertForbidden();
    }

    // ═══════════════ Identidad real del archivo: checksum y disco canónico ═══════════════

    public function test_signed_url_revoked_when_content_replaced_with_same_size(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $book = $this->localBook(); // contenido 'EPUBDATA' (8 bytes)
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        // Mismo path, contenido DISTINTO del MISMO tamaño → checksum cambia → 404.
        Storage::disk('public')->put($book->file_path, 'DATAEPUB');
        $this->get($url)->assertNotFound();
    }

    public function test_file_resolves_from_canonical_disk_r2_preferred(): void
    {
        $book = $this->book(['file_path' => 'books/dup.epub']);
        Storage::disk('r2_books')->put('books/dup.epub', 'R2CONTENT');
        Storage::disk('public')->put('books/dup.epub', 'PUBLIC-DIFFERENT');

        $resolved = app(BookAccessPolicy::class)->resolveBookFile($book);
        $this->assertSame('r2_books', $resolved['disk'], 'El disco canónico es determinista (R2 primero).');

        Sanctum::actingAs(User::factory()->create());
        $this->get($this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url'))->assertOk();
    }

    public function test_signed_url_revoked_when_file_moves_disk(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $book = $this->localBook(); // en public
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        // El archivo pasa a R2 (mismo path, mismo contenido) y se borra de public → el
        // disco canónico resuelto cambia → fingerprint cambia (incluye disco) → 404.
        Storage::disk('r2_books')->put($book->file_path, 'EPUBDATA');
        Storage::disk('public')->delete($book->file_path);
        $this->get($url)->assertNotFound();
    }

    // ═══════════════ Matriz: staff, revocación de rol/propietario, cuenta, firma ═══════════════

    public function test_moderator_of_hidden_book_roundtrip(): void
    {
        $mod = User::factory()->create();
        $mod->assignRole('moderator');
        $book = $this->localBook(['is_hidden' => true]);

        Sanctum::actingAs($mod);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();
    }

    public function test_staff_role_removed_after_url_issued_denies(): void
    {
        $mod = User::factory()->create();
        $mod->assignRole('moderator');
        $book = $this->localBook(['is_hidden' => true]);

        Sanctum::actingAs($mod);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        $mod->removeRole('moderator');
        $this->get($url)->assertNotFound(); // ya no es staff; libro oculto → 404
    }

    public function test_owner_change_after_url_issued_denies_previous_owner(): void
    {
        $owner = User::factory()->create();
        $book = $this->localBook(['is_hidden' => true, 'creator_id' => $owner->id]);

        Sanctum::actingAs($owner);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        $book->update(['creator_id' => User::factory()->create()->id]);
        $this->get($url)->assertNotFound(); // el antiguo dueño ya no es owner → 404
    }

    public function test_suspended_account_gets_423_on_private_url(): void
    {
        $owner = User::factory()->create();
        $book = $this->localBook(['is_hidden' => true, 'creator_id' => $owner->id]);

        Sanctum::actingAs($owner);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');

        $owner->update(['account_status' => 'suspended']);
        $this->getJson($url)->assertStatus(423);
    }

    public function test_expired_signature_is_rejected(): void
    {
        $book = $this->localBook();
        $url = URL::temporarySignedRoute('books.file-proxy.signed', now()->subMinute(), [
            'book' => $book->slug, 'v' => $this->fingerprint($book),
        ]);
        $this->get($url)->assertForbidden();
    }

    public function test_premium_plus_via_real_subscription_and_cancellation(): void
    {
        $user = User::factory()->create();
        $book = $this->localBook(['access_type' => 'premium', 'in_unlimited_catalog' => true]);
        $this->paidChapter($book);
        Subscription::create([
            'user_id' => $user->id, 'plan' => 'premium_plus', 'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        Sanctum::actingAs($user);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $this->get($url)->assertOk();

        // Cancelación REAL de la suscripción → activePlan null → 403.
        Subscription::where('user_id', $user->id)->update(['status' => 'canceled']);
        $this->get($url)->assertForbidden();
    }

    public function test_private_route_headers_are_private_no_store_and_no_cors(): void
    {
        $owner = User::factory()->create();
        $book = $this->localBook(['is_hidden' => true, 'creator_id' => $owner->id]);

        Sanctum::actingAs($owner);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');
        $resp = $this->get($url)->assertOk();

        $cc = (string) $resp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cc);
        $this->assertStringContainsString('no-store', $cc);
        $resp->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_other_entitled_user_cannot_use_recipient_bound_url(): void
    {
        $user = User::factory()->create();
        $book = $this->localBook();
        $ch = $this->paidChapter($book);
        $this->unlockChapter($user, $book, $ch);

        Sanctum::actingAs($user);
        $url = $this->getJson("/api/books/{$book->slug}/secure-file")->assertOk()->json('url');

        // Otro usuario con SU PROPIO unlock no puede usar ESTA URL (destinatario 'u').
        $other = User::factory()->create();
        $this->unlockChapter($other, $book, $ch);
        Sanctum::actingAs($other);
        $this->get($url)->assertForbidden();
    }
}
