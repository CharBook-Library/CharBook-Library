<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\ManualEntitlement;
use App\Models\OfflineDevice;
use App\Models\OfflineLicense;
use App\Models\Subscription;
use App\Models\SubscriptionRead;
use App\Models\Unlock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineDownloadsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = ['id' => 'phone-0000-0000-0000-0001', 'platform' => 'ios', 'name' => 'iPhone de prueba'];

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('scout.driver', null);
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('r2_books');
    }

    public function test_guests_free_and_premium_readers_cannot_download(): void
    {
        $book = $this->series(true);

        $this->postJson($this->url($book), ['device' => self::PHONE])->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson($this->url($book), ['device' => self::PHONE])->assertForbidden();

        Sanctum::actingAs($this->subscribed('premium'));
        $this->postJson($this->url($book), ['device' => self::PHONE])->assertForbidden();

        $this->assertSame(0, OfflineDevice::count());
        $this->assertSame(0, OfflineLicense::count());
    }

    public function test_plus_gets_published_chapters_as_an_app_package(): void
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

        $res = $this->postJson($this->url($book), ['device' => self::PHONE])->assertOk();

        $sections = $res->json('package.sections');
        $this->assertSame(['Capítulo 1', 'Capítulo 2'], array_column($sections, 'title'));
        $this->assertSame(
            $book->chapters()->where('is_published', true)->orderBy('position')->pluck('id')->map(fn ($id) => (int) $id)->all(),
            array_column($sections, 'chapter_id'),
        );
        $this->assertStringContainsString('áéíóú ñ', $sections[0]['body']);
        $this->assertStringNotContainsString('Borrador secreto', json_encode($sections, JSON_UNESCAPED_UNICODE));

        $license = OfflineLicense::sole();
        $this->assertStringContainsString('@'.$reader->username, $res->json('package.mark'));
        $this->assertStringContainsString($license->displayCode(), $res->json('package.mark'));
        $this->assertSame($license->fingerprint, $res->json('license.fingerprint'));
        $this->assertSame($book->slug, $res->json('package.book.slug'));
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $license->expires_at->timestamp, 5);
        $this->assertStringStartsWith('application/json', (string) $res->headers->get('content-type'));

        $device = OfflineDevice::sole();
        $this->assertSame('ios', $device->platform);
        $this->assertSame('iPhone de prueba', $device->name);
        $this->assertSame(OfflineDevice::hashFor(self::PHONE['id']), $device->device_hash);
        $this->assertStringNotContainsString(self::PHONE['id'], json_encode(OfflineDevice::sole()->getAttributes()));
    }

    public function test_public_domain_epub_becomes_readable_sections(): void
    {
        $book = $this->fullBook('r2_books', 'books/quijote.epub', $this->epub([
            str_repeat('En un lugar de la Mancha, de cuyo nombre no quiero acordarme. ', 6),
            str_repeat('Vivía un hidalgo de los de lanza en astillero y adarga antigua. ', 6),
        ]));
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $res = $this->postJson($this->url($book), ['device' => self::PHONE])->assertOk();

        $this->assertStringContainsString('lugar de la Mancha', $res->json('package.sections.0.body'));
        $this->assertNull($res->json('package.sections.0.chapter_id'));
        $this->assertSame(1, OfflineLicense::count());
    }

    public function test_pdf_comic_and_closed_works_cannot_be_downloaded(): void
    {
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $pdf = $this->fullBook('public', 'books/original.pdf', "%PDF-1.4\n% libro original\n%%EOF", ['file_type' => 'pdf']);
        $this->postJson($this->url($pdf), ['device' => self::PHONE])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'format_unavailable');

        $comic = $this->series(true, ['work_format' => 'comic']);
        $this->postJson($this->url($comic), ['device' => self::PHONE])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'format_not_supported');

        $closed = $this->series(false);
        $this->postJson($this->url($closed), ['device' => self::PHONE])
            ->assertForbidden()
            ->assertJsonPath('reason', 'download_not_allowed');

        $this->assertSame(0, OfflineLicense::count());
        $this->assertSame(0, OfflineDevice::count());
    }

    public function test_device_payload_is_validated(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson($this->url($book))->assertStatus(422);
        $this->postJson($this->url($book), ['device' => ['id' => 'corto', 'platform' => 'ios']])->assertStatus(422);
        $this->postJson($this->url($book), ['device' => ['id' => self::PHONE['id'], 'platform' => 'windows']])->assertStatus(422);
        $this->postJson('/api/offline/sync', ['device' => ['id' => self::PHONE['id']], 'reads' => [['book_id' => $book->id, 'read_at' => 'ayer']]])->assertStatus(422);

        $this->postJson($this->url($book), ['device' => ['id' => self::PHONE['id'], 'platform' => 'android', 'name' => "  \u{0007}Mi   teléfono\n "]])->assertOk();
        $this->assertSame('Mi teléfono', OfflineDevice::sole()->name);
    }

    public function test_only_three_devices_can_hold_downloads(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));

        foreach ([1, 2, 3] as $n) {
            $this->postJson($this->url($book), ['device' => $this->device($n)])->assertOk();
        }

        $res = $this->postJson($this->url($book), ['device' => $this->device(4)])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'device_limit');
        $this->assertCount(3, $res->json('devices'));
        $this->assertSame(3, OfflineDevice::count());

        $this->deleteJson('/api/offline/devices/'.$res->json('devices.0.id'))->assertOk();
        $this->postJson($this->url($book), ['device' => $this->device(4)])->assertOk();

        $this->assertSame(3, OfflineDevice::query()->active()->count());
        $this->assertSame(3, OfflineLicense::query()->active()->count());
        $this->assertSame('device_removed', OfflineLicense::query()->whereNotNull('revoked_at')->sole()->revoke_reason);
    }

    public function test_each_device_holds_at_most_the_configured_number_of_books(): void
    {
        Config::set('downloads.offline.max_books_per_device', 2);
        [$first, $second, $third] = [$this->series(true), $this->series(true), $this->series(true)];
        Sanctum::actingAs($this->subscribed('premium_plus'));

        $this->postJson($this->url($first), ['device' => self::PHONE])->assertOk();
        $this->postJson($this->url($second), ['device' => self::PHONE])->assertOk();
        $this->postJson($this->url($first), ['device' => self::PHONE])->assertOk();
        $this->postJson($this->url($third), ['device' => self::PHONE])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'book_limit');

        $this->deleteJson('/api/offline/books/'.$first->id.'?device='.self::PHONE['id'])->assertOk();
        $this->postJson($this->url($third), ['device' => self::PHONE])->assertOk();

        $this->assertSame('removed_by_user', OfflineLicense::where('book_id', $first->id)->sole()->revoke_reason);
        $this->assertSame(2, OfflineLicense::query()->active()->count());
    }

    public function test_permission_ends_with_a_cancelled_plan_or_a_gift(): void
    {
        $book = $this->series(true);

        $leaving = $this->subscribed('premium_plus', [
            'cancel_at_period_end' => true,
            'current_period_end' => now()->addDays(5),
        ]);
        Sanctum::actingAs($leaving);
        $this->postJson($this->url($book), ['device' => self::PHONE])->assertOk();
        $this->assertEqualsWithDelta(
            now()->addDays(5)->timestamp,
            OfflineLicense::where('user_id', $leaving->id)->sole()->expires_at->timestamp,
            5,
        );

        $gifted = User::factory()->create();
        ManualEntitlement::forceCreate([
            'user_id' => $gifted->id,
            'plan' => 'premium_plus',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(7),
            'reason' => 'Regalo de prueba',
        ]);
        Sanctum::actingAs($gifted);
        $this->postJson($this->url($book), ['device' => $this->device(9)])->assertOk();
        $this->assertEqualsWithDelta(
            now()->addDays(7)->timestamp,
            OfflineLicense::where('user_id', $gifted->id)->sole()->expires_at->timestamp,
            5,
        );
    }

    public function test_sync_renews_copies_and_flags_changed_content(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));
        $fingerprint = $this->postJson($this->url($book), ['device' => self::PHONE])->json('license.fingerprint');

        $this->travel(10)->days();
        $this->sync([[$book->id, $fingerprint]])
            ->assertOk()
            ->assertJsonPath('device_active', true)
            ->assertJsonPath('plan_active', true)
            ->assertJsonPath('items.0.status', 'active');
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, OfflineLicense::sole()->expires_at->timestamp, 5);

        $book->chapters()->orderBy('position')->first()->forceFill(['body' => 'Texto corregido por el autor.'])->save();
        $this->sync([[$book->id, $fingerprint]])->assertJsonPath('items.0.status', 'outdated');
    }

    public function test_sync_revokes_every_copy_when_the_plan_ends(): void
    {
        $book = $this->series(true);
        $reader = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);
        $fingerprint = $this->postJson($this->url($book), ['device' => self::PHONE])->json('license.fingerprint');

        Subscription::where('user_id', $reader->id)->update(['status' => 'canceled']);

        $this->sync([[$book->id, $fingerprint]])
            ->assertOk()
            ->assertJsonPath('plan_active', false)
            ->assertJsonPath('items.0.status', 'revoked')
            ->assertJsonPath('items.0.reason', 'plan_ended');
        $this->assertSame('plan_ended', OfflineLicense::sole()->revoke_reason);
        $this->postJson($this->url($book), ['device' => self::PHONE])->assertForbidden();
    }

    public function test_sync_revokes_a_copy_when_the_creator_disables_downloads(): void
    {
        $book = $this->series(true);
        Sanctum::actingAs($this->subscribed('premium_plus'));
        $fingerprint = $this->postJson($this->url($book), ['device' => self::PHONE])->json('license.fingerprint');

        $book->forceFill(['allow_download' => false])->save();

        $this->sync([[$book->id, $fingerprint]])
            ->assertJsonPath('items.0.status', 'revoked')
            ->assertJsonPath('items.0.reason', 'unavailable');
        $this->assertNotNull(OfflineLicense::sole()->revoked_at);
    }

    public function test_copies_missing_on_the_device_free_their_slot(): void
    {
        [$kept, $lost, $never] = [$this->series(true), $this->series(true), $this->series(true)];
        Sanctum::actingAs($this->subscribed('premium_plus'));
        $fingerprint = $this->postJson($this->url($kept), ['device' => self::PHONE])->json('license.fingerprint');
        $this->postJson($this->url($lost), ['device' => self::PHONE])->assertOk();

        $res = $this->sync([[$kept->id, $fingerprint], [$never->id, str_repeat('a', 64)]])->assertOk();

        $items = collect($res->json('items'))->keyBy('book_id');
        $this->assertSame('active', $items[$kept->id]['status']);
        $this->assertSame('not_licensed', $items[$never->id]['reason']);
        $this->assertSame('missing_on_device', OfflineLicense::where('book_id', $lost->id)->sole()->revoke_reason);
        $this->assertNull(OfflineLicense::where('book_id', $kept->id)->sole()->revoked_at);
    }

    public function test_removed_foreign_or_unknown_devices_must_wipe_their_downloads(): void
    {
        $book = $this->series(true);
        $reader = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);
        $fingerprint = $this->postJson($this->url($book), ['device' => self::PHONE])->json('license.fingerprint');
        $device = OfflineDevice::sole();

        Sanctum::actingAs($this->subscribed('premium_plus'));
        $this->deleteJson('/api/offline/devices/'.$device->id)->assertNotFound();
        $this->getJson('/api/offline/devices')->assertOk()->assertJsonCount(0, 'data');
        $this->sync([[$book->id, $fingerprint]])->assertOk()->assertJsonPath('device_active', false);
        $this->assertNull(OfflineLicense::sole()->revoked_at);

        Sanctum::actingAs($reader);
        $this->getJson('/api/offline/devices?device='.self::PHONE['id'])
            ->assertOk()
            ->assertJsonPath('data.0.current', true)
            ->assertJsonPath('data.0.downloads', 1)
            ->assertJsonPath('limits.max_devices', 3)
            ->assertJsonPath('limits.max_offline_days', 30);
        $this->deleteJson('/api/offline/devices/'.$device->id)->assertOk();

        $this->assertSame('device_removed', OfflineLicense::sole()->revoke_reason);
        $this->sync([[$book->id, $fingerprint]])
            ->assertOk()
            ->assertJsonPath('device_active', false)
            ->assertJsonPath('items', []);
        $this->postJson('/api/offline/sync', ['device' => ['id' => 'unknown-device-0000-0001'], 'items' => []])
            ->assertOk()
            ->assertJsonPath('device_active', false);
    }

    public function test_offline_reads_reach_the_author_fund_once_synced(): void
    {
        [$creator, $book, $first, $second] = $this->paidSeries();
        $other = $this->paidSeries()[1];
        $reader = $this->subscribed('premium_plus');
        Sanctum::actingAs($reader);
        $fingerprint = $this->postJson($this->url($book), ['device' => self::PHONE])->assertOk()->json('license.fingerprint');
        $this->assertSame(0, SubscriptionRead::count());

        $this->travel(2)->hours();
        $this->sync([[$book->id, $fingerprint]], [
            ['book_id' => $book->id, 'chapter_id' => $first->id, 'read_at' => now()->subHour()->toIso8601String()],
            ['book_id' => $book->id, 'chapter_id' => $first->id, 'read_at' => now()->subMinutes(30)->toIso8601String()],
            ['book_id' => $book->id, 'chapter_id' => $second->id, 'read_at' => now()->addDay()->toIso8601String()],
            ['book_id' => $book->id, 'chapter_id' => $second->id, 'read_at' => now()->subDays(3)->toIso8601String()],
            ['book_id' => $other->id, 'chapter_id' => $other->chapters()->value('id'), 'read_at' => now()->subHour()->toIso8601String()],
        ])->assertOk()->assertJsonPath('reads_processed', 5);

        $read = SubscriptionRead::sole();
        $this->assertSame($first->id, (int) $read->chapter_id);
        $this->assertSame($creator->id, (int) $read->creator_id);
        $this->assertSame('premium_plus', $read->plan);
    }

    public function test_offline_reads_of_chapters_bought_with_coins_are_not_counted_twice(): void
    {
        [, $book, $first, $second] = $this->paidSeries();
        $reader = $this->subscribed('premium_plus');
        Unlock::create(['user_id' => $reader->id, 'book_id' => $book->id, 'chapter_id' => $first->id, 'source' => 'single']);
        Sanctum::actingAs($reader);
        $fingerprint = $this->postJson($this->url($book), ['device' => self::PHONE])->assertOk()->json('license.fingerprint');

        $this->sync([[$book->id, $fingerprint]], [
            ['book_id' => $book->id, 'chapter_id' => $first->id, 'read_at' => now()->toIso8601String()],
            ['book_id' => $book->id, 'chapter_id' => $second->id, 'read_at' => now()->toIso8601String()],
        ])->assertOk();

        $this->assertSame([$second->id], SubscriptionRead::pluck('chapter_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_offline_reads_from_a_gifted_plan_do_not_reach_the_fund(): void
    {
        [, $book, $first] = $this->paidSeries();
        $gifted = User::factory()->create();
        ManualEntitlement::forceCreate([
            'user_id' => $gifted->id,
            'plan' => 'premium_plus',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
            'reason' => 'Regalo de prueba',
        ]);
        Sanctum::actingAs($gifted);
        $fingerprint = $this->postJson($this->url($book), ['device' => self::PHONE])->assertOk()->json('license.fingerprint');

        $this->sync([[$book->id, $fingerprint]], [
            ['book_id' => $book->id, 'chapter_id' => $first->id, 'read_at' => now()->toIso8601String()],
        ])->assertOk();

        $this->assertSame(0, SubscriptionRead::count());
    }

    private function url(Book $book): string
    {
        return "/api/offline/books/{$book->slug}";
    }

    private function device(int $n): array
    {
        return ['id' => sprintf('device-%04d-0000-0000-0000', $n), 'platform' => 'android', 'name' => "Teléfono {$n}"];
    }

    private function sync(array $items, array $reads = [])
    {
        return $this->postJson('/api/offline/sync', [
            'device' => ['id' => self::PHONE['id']],
            'items' => array_map(fn (array $item) => ['book_id' => $item[0], 'fingerprint' => $item[1]], $items),
            'reads' => $reads,
        ]);
    }

    private function series(bool $allow, array $attrs = []): Book
    {
        $book = Book::create(array_merge([
            'title' => 'Obra sin conexión '.uniqid(),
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

    private function paidSeries(): array
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $book = Book::create([
            'title' => 'Obra de pago '.uniqid(),
            'description' => 'Fixture',
            'author_id' => Author::factory()->create()->id,
            'creator_id' => $creator->id,
            'access_type' => 'premium',
            'allow_download' => true,
            'language' => 'es',
            'is_published' => true,
            'is_original' => true,
            'work_format' => 'serie',
            'monetization' => ['free_chapters' => 0, 'packs' => [3, 5, 10], 'pack_discount_pct' => ['3' => 5]],
        ]);

        $chapters = [];
        foreach ([1, 2] as $n) {
            $chapters[] = Chapter::create([
                'book_id' => $book->id,
                'number' => $n,
                'title' => "Capítulo de pago {$n}",
                'body' => "Texto de pago {$n}.",
                'position' => $n,
                'is_published' => true,
                'coin_price' => 10,
            ]);
        }

        return [$creator, $book->fresh(), $chapters[0]->fresh(), $chapters[1]->fresh()];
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

    private function subscribed(string $plan, array $attrs = []): User
    {
        $user = User::factory()->create();
        Subscription::forceCreate(array_merge([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ], $attrs));

        return $user;
    }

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
