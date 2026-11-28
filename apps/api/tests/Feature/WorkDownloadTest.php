<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WorkDownload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WorkDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('scout.driver', null);
        Config::set('downloads.pdf.encrypt', false);
        Config::set('downloads.pdf.compress', false);
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('r2_books');
    }

    public function test_guest_cannot_request_a_download(): void
    {
        $book = $this->series(true);

        $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'pdf'])->assertUnauthorized();
    }

    public function test_free_and_premium_readers_cannot_download(): void
    {
        $book = $this->series(true);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/books/{$book->slug}/downloads")->assertForbidden();

        Sanctum::actingAs($this->subscribed('premium'));
        $this->postJson("/api/books/{$book->slug}/downloads")->assertForbidden();

        $this->assertSame(0, WorkDownload::count());
    }

    public function test_the_old_public_download_route_is_gone(): void
    {
        $book = $this->series(true);

        $this->get("/api/books/{$book->slug}/download")->assertNotFound();
    }

    public function test_plus_cannot_download_when_the_creator_did_not_allow_it(): void
    {
        $book = $this->series(false);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/downloads")
            ->assertForbidden()
            ->assertJsonPath('reason', 'download_not_allowed');
    }

    public function test_plus_gets_a_personal_pdf_with_only_published_chapters(): void
    {
        $book = $this->series(true);
        Chapter::create([
            'book_id' => $book->id,
            'number' => 9,
            'title' => 'Borrador secreto',
            'body' => 'Texto que todavía no se publica.',
            'position' => 9,
            'is_published' => false,
            'coin_price' => 0,
        ]);
        $reader = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);

        $res = $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'pdf'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.format', 'pdf');

        $download = WorkDownload::sole();
        $file = $this->get($res->json('data.download_url'));

        $file->assertOk();
        $this->assertSame('application/pdf', $file->headers->get('content-type'));
        $this->assertStringContainsString('attachment', (string) $file->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', (string) $file->headers->get('cache-control'));
        $pdf = $file->streamedContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString($this->utf16($download->displayCode()), $pdf);
        $this->assertStringContainsString($this->utf16('@'.$reader->username), $pdf);
        $this->assertStringContainsString($this->utf16('Capítulo 1'), $pdf);
        $this->assertStringNotContainsString($this->utf16('Borrador secreto'), $pdf);
        $this->assertSame(1, (int) $book->fresh()->downloads_count);
        $this->assertSame(1, $download->fresh()->download_count);
    }

    public function test_pdf_is_encrypted_against_copying_by_default(): void
    {
        Config::set('downloads.pdf.encrypt', true);
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $url = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.download_url');
        $pdf = $this->get($url)->streamedContent();

        $this->assertStringContainsString('/Encrypt', $pdf);
        $this->assertStringContainsString('/Filter /Standard', $pdf);
    }

    public function test_plus_gets_a_personal_epub(): void
    {
        $book = $this->series(true);
        $reader = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);

        $url = $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'epub'])
            ->assertOk()
            ->json('data.download_url');
        $download = WorkDownload::sole();

        $file = $this->get($url)->assertOk();
        $this->assertSame('application/epub+zip', $file->headers->get('content-type'));

        $entries = $this->zipEntries($file->streamedContent());
        $this->assertSame('application/epub+zip', $entries['mimetype']);
        $this->assertStringContainsString($download->displayCode(), $entries['OEBPS/chap1.xhtml']);
        $this->assertStringContainsString('@'.$reader->username, $entries['OEBPS/title.xhtml']);
        $this->assertStringContainsString('Todos los derechos reservados', $entries['OEBPS/content.opf']);
    }

    public function test_public_domain_book_stored_in_r2_can_be_downloaded(): void
    {
        $book = $this->fullBook('r2_books', 'books/quijote.epub', $this->epub([
            str_repeat('En un lugar de la Mancha, de cuyo nombre no quiero acordarme. ', 6),
            str_repeat('Vivía un hidalgo de los de lanza en astillero y adarga antigua. ', 6),
        ]));
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $pdfUrl = $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'pdf'])
            ->assertOk()
            ->json('data.download_url');
        $this->assertStringStartsWith('%PDF-', $this->get($pdfUrl)->assertOk()->streamedContent());

        $epubUrl = $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'epub'])
            ->assertOk()
            ->json('data.download_url');
        $entries = $this->zipEntries($this->get($epubUrl)->assertOk()->streamedContent());
        $this->assertStringContainsString('lugar de la Mancha', $entries['OEBPS/chap1.xhtml']);
        $this->assertStringContainsString('lectura personal', $entries['OEBPS/content.opf']);
    }

    public function test_original_pdf_is_served_unchanged_and_only_as_pdf(): void
    {
        $bytes = "%PDF-1.4\n% libro original\n%%EOF";
        $book = $this->fullBook('public', 'books/original.pdf', $bytes, ['file_type' => 'pdf']);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $url = $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'pdf'])
            ->assertOk()
            ->json('data.download_url');
        $this->assertSame($bytes, $this->get($url)->assertOk()->streamedContent());

        $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'epub'])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'format_unavailable');
    }

    public function test_book_file_is_never_served_while_chapters_are_unpublished(): void
    {
        $book = $this->fullBook('public', 'books/manuscrito.pdf', "%PDF-1.4\n%%EOF", ['file_type' => 'pdf']);
        Chapter::create([
            'book_id' => $book->id,
            'number' => 1,
            'title' => 'Próximamente',
            'body' => null,
            'position' => 1,
            'is_published' => false,
            'coin_price' => 0,
        ]);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/downloads")
            ->assertNotFound()
            ->assertJsonPath('reason', 'nothing_to_download');
    }

    public function test_comics_cannot_be_downloaded(): void
    {
        $book = $this->series(true, ['work_format' => 'comic']);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/downloads")
            ->assertStatus(422)
            ->assertJsonPath('reason', 'format_not_supported');
    }

    public function test_tampered_or_expired_links_are_rejected(): void
    {
        $book = $this->series(true);
        $reader = $this->subscribed('premium_plus');
        $other = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);

        $url = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.download_url');

        $this->get(str_replace('u='.$reader->id, 'u='.$other->id, $url))->assertForbidden();
        $this->get(preg_replace('/signature=[^&]+/', 'signature=abc', $url))->assertForbidden();

        $this->travel(11)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_link_stops_working_when_the_plan_ends(): void
    {
        $book = $this->series(true);
        $reader = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);

        $url = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.download_url');
        Subscription::where('user_id', $reader->id)->update(['status' => 'canceled', 'current_period_end' => now()->subDay()]);

        $this->get($url)->assertForbidden();
    }

    public function test_link_stops_working_when_the_creator_disables_downloads(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $url = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.download_url');
        $book->update(['allow_download' => false]);

        $this->get($url)->assertNotFound();
    }

    public function test_a_ready_download_is_reused_instead_of_generated_again(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $first = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.code');
        $second = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.code');

        $this->assertSame($first, $second);
        $this->assertSame(1, WorkDownload::count());
    }

    public function test_daily_limit_applies_to_new_files(): void
    {
        Config::set('downloads.daily_per_user', 1);
        $first = $this->series(true);
        $second = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$first->slug}/downloads")->assertOk();
        $this->postJson("/api/books/{$first->slug}/downloads")->assertOk();
        $this->postJson("/api/books/{$second->slug}/downloads")
            ->assertStatus(429)
            ->assertJsonPath('reason', 'daily_limit');
    }

    public function test_status_is_private_to_its_owner(): void
    {
        $book = $this->series(true);
        $reader = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);
        $code = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.code');

        $this->getJson("/api/downloads/{$code}")->assertOk()->assertJsonPath('data.status', 'ready');

        Sanctum::actingAs($this->subscribed('premium_plus'));
        $this->getJson("/api/downloads/{$code}")->assertNotFound();
    }

    public function test_expired_files_are_pruned(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));
        $this->postJson("/api/books/{$book->slug}/downloads")->assertOk();
        $download = WorkDownload::sole();
        Storage::disk('local')->assertExists($download->path);

        $this->travel(25)->hours();
        $this->artisan('downloads:prune')->assertSuccessful();

        Storage::disk('local')->assertMissing($download->path);
        $this->assertSame(WorkDownload::STATUS_EXPIRED, $download->fresh()->status);
        $this->getJson("/api/downloads/{$download->code}")->assertOk()->assertJsonPath('data.status', 'expired');
    }

    public function test_book_detail_exposes_the_available_formats(): void
    {
        $series = $this->series(true);
        $pdfOnly = $this->fullBook('public', 'books/solo.pdf', "%PDF-1.4\n%%EOF", ['file_type' => 'pdf']);
        $closed = $this->series(false);
        $comic = $this->series(true, ['work_format' => 'comic']);

        $this->getJson("/api/books/{$series->slug}")->assertJsonPath('data.download_formats', ['pdf', 'epub']);
        $this->getJson("/api/books/{$pdfOnly->slug}")->assertJsonPath('data.download_formats', ['pdf']);
        $this->getJson("/api/books/{$closed->slug}")->assertJsonPath('data.download_formats', []);
        $this->getJson("/api/books/{$comic->slug}")->assertJsonPath('data.download_formats', []);
    }

    public function test_book_detail_hides_formats_that_cannot_be_built(): void
    {
        $pdfChapters = $this->series(true);
        Storage::disk('public')->put('chapters/uno.pdf', "%PDF-1.4\n%%EOF");
        $pdfChapters->chapters()->update(['body' => null, 'file_type' => 'pdf', 'file_path' => 'chapters/uno.pdf']);

        $drafts = $this->series(true, ['file_type' => 'pdf']);
        $drafts->chapters()->update(['is_published' => false]);

        $withDraft = $this->fullBook('public', 'books/manuscrito.pdf', "%PDF-1.4\n%%EOF", ['file_type' => 'pdf']);
        Chapter::create([
            'book_id' => $withDraft->id,
            'number' => 1,
            'title' => 'Próximamente',
            'body' => 'Borrador',
            'position' => 1,
            'is_published' => false,
            'coin_price' => 0,
        ]);

        $paid = $this->fullBook('public', 'books/premium.epub', 'PK', ['access_type' => 'premium']);

        Sanctum::actingAs($this->subscribed('premium_plus'));
        foreach ([$pdfChapters, $drafts, $withDraft, $paid] as $book) {
            $this->getJson("/api/books/{$book->slug}")->assertOk()->assertJsonPath('data.download_formats', []);
            $this->postJson("/api/books/{$book->slug}/downloads")
                ->assertNotFound()
                ->assertJsonPath('reason', 'nothing_to_download');
        }
    }

    public function test_book_detail_offers_attachment_and_catalog_formats(): void
    {
        $attachment = $this->series(true);
        Storage::disk('public')->put('chapters/uno.txt', "Texto del adjunto.\n\nOtro párrafo.");
        $attachment->chapters()->update(['body' => null, 'file_type' => 'txt', 'file_path' => 'chapters/uno.txt']);
        $catalog = $this->fullBook('public', 'books/catalogo.epub', 'PK', ['access_type' => 'premium', 'in_unlimited_catalog' => true]);

        $this->getJson("/api/books/{$attachment->slug}")->assertJsonPath('data.download_formats', ['pdf', 'epub']);
        $this->getJson("/api/books/{$catalog->slug}")->assertJsonPath('data.download_formats', ['pdf', 'epub']);
    }

    public function test_attachment_chapters_reuse_the_same_copy(): void
    {
        $book = $this->series(true);
        Storage::disk('public')->put('chapters/uno.txt', "Texto del adjunto para descargar.\n\nOtro párrafo.");
        $book->chapters()->where('number', 1)->update(['body' => null, 'file_type' => 'txt', 'file_path' => 'chapters/uno.txt']);
        Sanctum::actingAs($this->subscribed('premium_plus'));
        $this->travel(2)->seconds();

        $first = $this->postJson("/api/books/{$book->slug}/downloads")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->json('data.code');
        $second = $this->postJson("/api/books/{$book->slug}/downloads")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->json('data.code');

        $this->assertSame($first, $second);
        $this->assertSame(1, WorkDownload::count());
    }

    public function test_a_ready_copy_expires_when_the_work_changes(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));
        $res = $this->postJson("/api/books/{$book->slug}/downloads")->assertOk();
        $download = WorkDownload::sole();

        $book->chapters()->where('number', 2)->update(['is_published' => false]);

        $this->get($res->json('data.download_url'))->assertStatus(410);
        Storage::disk('local')->assertMissing($download->path);
        $this->getJson("/api/downloads/{$download->code}")
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.download_url', null);
        $this->assertNotSame(
            $download->code,
            $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->json('data.code'),
        );
    }

    public function test_a_catalog_copy_expires_when_the_book_leaves_the_catalog(): void
    {
        $book = $this->fullBook('public', 'books/licencia.epub', $this->epub([
            str_repeat('Texto con licencia temporal para los lectores del catálogo. ', 6),
        ]), ['access_type' => 'premium', 'in_unlimited_catalog' => true]);
        Sanctum::actingAs($this->subscribed('premium_plus'));
        $code = $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'epub'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->json('data.code');

        $book->update(['in_unlimited_catalog' => false]);

        $this->getJson("/api/downloads/{$code}")->assertOk()->assertJsonPath('data.status', 'expired');
        $this->postJson("/api/books/{$book->slug}/downloads", ['format' => 'epub'])
            ->assertNotFound()
            ->assertJsonPath('reason', 'nothing_to_download');
    }

    public function test_too_long_works_fail_without_a_file(): void
    {
        Config::set('downloads.max_pages', 2);
        $book = $this->series(true);
        $book->chapters()->where('number', 1)->update([
            'body' => implode("\n\n", array_fill(0, 80, str_repeat('Texto largo para llenar muchas páginas. ', 12))),
        ]);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson("/api/books/{$book->slug}/downloads")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.download_url', null)
            ->assertJsonPath('data.message', 'La obra es demasiado extensa para descargarse en un solo archivo.');
        $this->assertSame([], Storage::disk('local')->allFiles('downloads'));
    }

    public function test_a_giant_paragraph_renders_quickly(): void
    {
        $book = $this->series(true);
        $book->chapters()->where('number', 1)->update(['body' => str_repeat('Palabra larga sin saltos de párrafo ', 6000)]);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $started = microtime(true);
        $this->postJson("/api/books/{$book->slug}/downloads")->assertOk()->assertJsonPath('data.status', 'ready');

        $this->assertLessThan(15, microtime(true) - $started);
    }

    public function test_consent_is_recorded_when_the_creator_enables_downloads(): void
    {
        $creator = User::factory()->create();
        $book = $this->series(false, ['creator_id' => $creator->id, 'is_original' => true]);
        Sanctum::actingAs($creator);

        $this->patchJson("/api/me/works/{$book->id}", ['allow_download' => true])->assertOk();
        $book->refresh();
        $this->assertNotNull($book->download_consent_at);
        $this->assertSame($creator->id, (int) $book->download_consent_by);

        $this->patchJson("/api/me/works/{$book->id}", ['allow_download' => false])->assertOk();
        $book->refresh();
        $this->assertNull($book->download_consent_at);
        $this->assertNull($book->download_consent_by);
    }

    public function test_admin_can_allow_downloads_on_a_catalog_book(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $book = $this->fullBook('public', 'books/catalogo.epub', 'PK', ['allow_download' => false]);
        Sanctum::actingAs($admin);

        $this->putJson("/api/admin/books/{$book->slug}", ['allow_download' => '1'])
            ->assertOk()
            ->assertJsonPath('data.allow_download', true);

        $book->refresh();
        $this->assertTrue($book->allow_download);
        $this->assertSame($admin->id, (int) $book->download_consent_by);
    }

    public function test_admin_cannot_enable_downloads_on_a_creator_work(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $creator = User::factory()->create();
        $closed = $this->series(false, ['creator_id' => $creator->id]);
        $open = $this->series(true, ['creator_id' => $creator->id]);
        Sanctum::actingAs($admin);

        $this->putJson("/api/admin/books/{$closed->slug}", ['allow_download' => '1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['allow_download']);
        $this->assertFalse($closed->fresh()->allow_download);
        $this->assertNull($closed->fresh()->download_consent_at);

        $this->putJson("/api/admin/books/{$open->slug}", ['title' => 'Título corregido', 'allow_download' => '1'])->assertOk();
        $this->putJson("/api/admin/books/{$open->slug}", ['allow_download' => '0'])
            ->assertOk()
            ->assertJsonPath('data.allow_download', false);
        $this->putJson("/api/admin/books/{$open->slug}", ['allow_download' => '1'])->assertStatus(422);
    }

    public function test_work_create_requires_the_download_choice(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $res = $this->postJson('/api/me/works', [
            'title' => 'Obra de prueba',
            'description' => str_repeat('x', 40),
            'work_format' => 'serie',
            'language' => 'es',
            'age_rating' => 'all',
            'copyright_holder' => 'Yo',
            'is_original' => true,
        ]);

        $res->assertStatus(422)->assertJsonValidationErrors(['allow_download']);
    }

    private function series(bool $allow, array $attrs = []): Book
    {
        $book = Book::create(array_merge([
            'title' => 'Obra descargable '.uniqid(),
            'description' => 'Fixture',
            'author_id' => Author::factory()->create()->id,
            'access_type' => 'free',
            'allow_download' => $allow,
            'language' => 'es',
            'is_published' => true,
            'is_original' => true,
            'work_format' => 'serie',
            'monetization' => ['free_chapters' => 0],
        ], $attrs));

        foreach ([1, 2] as $n) {
            Chapter::create([
                'book_id' => $book->id,
                'number' => $n,
                'title' => "Capítulo {$n}",
                'body' => "Contenido del capítulo {$n}.\n\nSegundo párrafo con acentos: áéíóú ñ.",
                'position' => $n,
                'is_published' => true,
                'coin_price' => 0,
            ]);
        }

        return $book->fresh();
    }

    private function fullBook(string $disk, string $path, string $bytes, array $attrs = []): Book
    {
        Storage::disk($disk)->put($path, $bytes);

        return Book::create(array_merge([
            'title' => 'Libro completo '.uniqid(),
            'description' => 'Fixture',
            'author_id' => Author::factory()->create()->id,
            'access_type' => 'free',
            'allow_download' => true,
            'language' => 'es',
            'is_published' => true,
            'is_original' => false,
            'work_format' => 'libro_completo',
            'file_path' => $path,
            'file_type' => 'epub',
        ], $attrs))->fresh();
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

    private function utf16(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }

    /**
     * @return array<string, string>
     */
    private function zipEntries(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $entries[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($tmp);

        return $entries;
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
            $zip->addFromString("OEBPS/s{$i}.xhtml", "<?xml version=\"1.0\" encoding=\"utf-8\"?><html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>Parte {$i}</title></head><body><h1>Parte {$i}</h1><p>{$text}</p></body></html>");
        }

        $zip->addFromString('OEBPS/content.opf', "<?xml version=\"1.0\"?><package xmlns=\"http://www.idpf.org/2007/opf\" version=\"3.0\" unique-identifier=\"id\"><metadata xmlns:dc=\"http://purl.org/dc/elements/1.1/\"><dc:identifier id=\"id\">test</dc:identifier><dc:title>Libro</dc:title><dc:language>es</dc:language></metadata><manifest>{$manifest}</manifest><spine>{$spine}</spine></package>");
        $zip->close();

        $bytes = file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
