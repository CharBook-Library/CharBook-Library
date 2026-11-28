<?php

namespace Tests\Feature;

use App\Console\Commands\SeedPublicDomainLibrary;
use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * El seeder descarga de internet y escribe en un disco de objetos. Estas pruebas
 * NUNCA salen a la red ni tocan R2: `Http::fake()` y `Storage::fake()` lo impiden,
 * y cualquier petición no declarada revienta en vez de colarse.
 */
class SeedPublicDomainLibraryTest extends TestCase
{
    use RefreshDatabase;

    private const DISCO = 'r2_books';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(self::DISCO);
        // Sin argumentos, `Http::fake()` intercepta TODO: si el comando intentara una
        // URL no prevista, no habría salida real a internet.
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Book::flushEventListeners();
        parent::tearDown();
    }

    /** Un EPUB mínimo válido: firma ZIP y tamaño por encima del mínimo exigido. */
    private function epubFalso(int $bytes = 4096): string
    {
        return "PK\x03\x04".str_repeat('x', max(0, $bytes - 4));
    }

    private function correr(array $opciones = []): int
    {
        return $this->artisan('charbook:seed-public-domain', $opciones)->run();
    }

    // ═══════════════ Simulación: no escribe nada ═══════════════

    public function test_dry_run_touches_neither_network_nor_database_nor_disk(): void
    {
        Http::fake();

        $this->assertSame(0, $this->correr());

        $this->assertSame(0, Book::count(), 'La simulación no crea libros.');
        $this->assertSame(0, Author::count());
        $this->assertSame([], Storage::disk(self::DISCO)->allFiles());
        Http::assertNothingSent();
    }

    public function test_execute_without_the_exact_confirmation_is_refused(): void
    {
        Http::fake();

        $this->assertSame(1, $this->correr(['--execute' => true]));
        $this->assertSame(1, $this->correr(['--execute' => true, '--confirm' => 'CASI']));

        $this->assertSame(0, Book::count());
        $this->assertSame([], Storage::disk(self::DISCO)->allFiles());
        Http::assertNothingSent();
    }

    // ═══════════════ Guarda legal ═══════════════

    /**
     * Bloquea el catálogo real: si alguien añade mañana un autor fallecido en 1952 o
     * después, esta prueba lo caza antes de que llegue a producción.
     */
    public function test_every_catalogued_author_died_before_the_mexican_cutoff(): void
    {
        $catalogo = (new \ReflectionMethod(SeedPublicDomainLibrary::class, 'catalogo'))
            ->invoke(new SeedPublicDomainLibrary);

        $this->assertNotEmpty($catalogo);

        foreach ($catalogo as $libro) {
            $this->assertIsInt($libro['death_year'], "{$libro['title']}: sin año de defunción.");
            $this->assertLessThan(
                1952,
                $libro['death_year'],
                "{$libro['title']} — {$libro['author']} no cumple la regla mexicana.",
            );
        }
    }

    /**
     * El idioma se comprueba sobre la fila REALMENTE persistida, no sobre una
     * constante comparada consigo misma.
     */
    public function test_the_persisted_book_is_recorded_as_spanish(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo('2000'));

        $this->assertSame('es', Book::where('slug', 'don-quijote-de-la-mancha')->value('language'));
        $this->assertSame(0, Book::where('language', '!=', 'es')->count());
    }

    public function test_the_legal_guard_rejects_before_touching_network_database_or_disk(): void
    {
        Http::fake();
        $this->registrarComandoDePrueba(new CatalogoIlegalStub);

        $codigo = $this->artisan('charbook:seed-catalogo-ilegal', [
            '--execute' => true,
            '--confirm' => 'SEMBRAR_DOMINIO_PUBLICO',
        ])->run();

        $this->assertSame(1, $codigo, 'Un autor fallecido en 1960 debe abortar el lote.');
        $this->assertSame(0, Book::count(), 'No se crea ningún libro, ni siquiera los legales del lote.');
        $this->assertSame([], Storage::disk(self::DISCO)->allFiles());
        Http::assertNothingSent();
    }

    // ═══════════════ Siembra real ═══════════════

    public function test_it_stores_the_epub_and_records_the_provenance(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo('2000'));

        $libro = Book::where('slug', 'don-quijote-de-la-mancha')->firstOrFail();
        $this->assertSame('epub', $libro->file_type);
        $this->assertSame('free', $libro->access_type);
        $this->assertSame('es', $libro->language);
        $this->assertTrue((bool) $libro->is_published);
        Storage::disk(self::DISCO)->assertExists($libro->file_path);

        // Obra original en español: la procedencia lo dice explícitamente.
        $this->assertStringContainsString('Dominio público', $libro->copyright_holder);
        $this->assertStringContainsString('Project Gutenberg #2000', $libro->copyright_holder);
        $this->assertStringContainsString('escrita originalmente en español', $libro->copyright_holder);

        $this->assertSame(1616, Author::firstOrFail()->death_year);
    }

    public function test_a_translated_work_records_the_unverified_translator_risk(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/61851.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo('61851'));

        $libro = Book::where('slug', 'el-crimen-y-el-castigo')->firstOrFail();

        // El riesgo real queda escrito en la fila, no escondido en un comentario.
        $this->assertStringContainsString('TRADUCTOR NO VERIFICADO para México', $libro->copyright_holder);
        $this->assertStringNotContainsString('escrita originalmente', $libro->copyright_holder);
    }

    // ═══════════════ Cuarentena de traducciones sin verificar ═══════════════

    /**
     * El defecto que motivó este follow-up: escribir la advertencia en la fila no
     * impedía que el libro se publicara, se mostrara y se descargara. Los cuatro
     * campos deben caer a la vez; cualquiera suelto deja una puerta abierta.
     */
    public function test_an_unverified_translation_is_quarantined_on_every_axis(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/61851.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo('61851'));

        $libro = Book::where('slug', 'el-crimen-y-el-castigo')->firstOrFail();

        $this->assertFalse((bool) $libro->is_published, 'No debe quedar publicada.');
        $this->assertTrue((bool) $libro->is_hidden, 'Debe quedar oculta.');
        $this->assertFalse((bool) $libro->allow_download, 'No debe poder descargarse.');
        $this->assertFalse((bool) $libro->is_featured, 'No debe destacarse.');

        // Con is_published=false e is_hidden=true, Scout la deja fuera del índice.
        $this->assertFalse($libro->shouldBeSearchable(), 'No debe ser indexable.');

        // El EPUB sí se conserva: es material pendiente de revisión, no basura.
        Storage::disk(self::DISCO)->assertExists($libro->file_path);
    }

    public function test_a_spanish_original_stays_publicly_visible(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo('2000'));

        $libro = Book::where('slug', 'don-quijote-de-la-mancha')->firstOrFail();

        $this->assertTrue((bool) $libro->is_published);
        $this->assertFalse((bool) $libro->is_hidden);
        $this->assertTrue((bool) $libro->allow_download);
        $this->assertTrue($libro->shouldBeSearchable(), 'La obra legítima sí se indexa.');

        // `featured` legítimo del catálogo: el Quijote lo trae marcado.
        $this->assertTrue((bool) $libro->is_featured);
        $this->assertStringContainsString('escrita originalmente en español', $libro->copyright_holder);
    }

    /**
     * Un mismo lote con las dos clases de obra: la legítima sale al catálogo y la
     * traducción queda retenida, sin que una arrastre a la otra.
     */
    public function test_a_mixed_batch_publishes_only_the_verified_work(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response($this->epubFalso(), 200),
            'www.gutenberg.org/ebooks/61851.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo('2000,61851'));

        $this->assertSame(2, Book::count(), 'Las dos filas se crean.');

        $publicables = Book::where('is_published', true)->where('is_hidden', false)->pluck('slug');
        $this->assertSame(['don-quijote-de-la-mancha'], $publicables->all());

        $this->assertSame(
            1,
            Book::where('is_published', false)->where('is_hidden', true)->where('allow_download', false)->count(),
            'La traducción queda retenida en los tres ejes.',
        );
    }

    /**
     * El catálogo declara nueve traducciones y algunas vienen marcadas como
     * destacadas. La cuarentena debe ANULAR ese `featured`, no heredarlo: sin esta
     * comprobación la prueba de arriba podría pasar por casualidad, sobre una obra
     * que nunca fue destacada.
     */
    public function test_quarantine_overrides_a_featured_flag_from_the_catalogue(): void
    {
        $catalogo = (new \ReflectionMethod(SeedPublicDomainLibrary::class, 'catalogo'))
            ->invoke(new SeedPublicDomainLibrary);

        $traducidas = array_filter($catalogo, fn (array $l) => ($l['translated'] ?? false) === true);
        $this->assertCount(9, $traducidas, 'El catálogo declara nueve traducciones.');

        $destacadas = array_filter($traducidas, fn (array $l) => ($l['featured'] ?? false) === true);
        $this->assertNotEmpty($destacadas, 'Debe existir al menos una traducción destacada que anular.');

        // «El crimen y el castigo» viene con featured=true y traducida: el caso exacto.
        $caso = array_values($destacadas)[0];
        Http::fake([
            "www.gutenberg.org/ebooks/{$caso['gutenberg_id']}.epub3.images" => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo((string) $caso['gutenberg_id']));

        $libro = Book::firstOrFail();
        $this->assertTrue((bool) ($caso['featured'] ?? false), 'El catálogo la marcaba destacada…');
        $this->assertFalse((bool) $libro->is_featured, '…y la cuarentena lo anula.');
    }

    // ═══════════════ Idempotencia ═══════════════

    public function test_a_second_run_creates_no_duplicates_and_re_downloads_nothing(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        $this->assertSame(0, $this->ejecutarSolo('2000'));
        $this->assertSame(1, Book::count());
        Http::assertSentCount(1);

        // Segunda pasada: ni un libro más, ni una descarga más.
        $this->assertSame(0, $this->ejecutarSolo('2000'));
        $this->assertSame(1, Book::count(), 'La segunda ejecución no debe duplicar.');
        $this->assertSame(1, Author::count(), 'Ni duplicar autores.');
        Http::assertSentCount(1, 'La segunda ejecución no vuelve a descargar.');
    }

    public function test_it_reuses_existing_authors_and_categories(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/17013.epub3.images' => Http::response($this->epubFalso(), 200),
            'www.gutenberg.org/ebooks/17340.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        // Dos obras del MISMO autor (Galdós) y con categorías solapadas.
        $this->assertSame(0, $this->ejecutarSolo('17013,17340'));

        $this->assertSame(2, Book::count());
        $this->assertSame(1, Author::where('name', 'Benito Pérez Galdós')->count());
        $this->assertSame(1, Category::where('name', 'Clásicos')->count());
    }

    // ═══════════════ Fallo cerrado ═══════════════

    public function test_a_non_epub_response_stores_nothing(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response(str_repeat('no soy un zip', 500), 200),
        ]);

        $this->assertSame(1, $this->ejecutarSolo('2000'));
        $this->assertSame(0, Book::count());
        $this->assertSame([], Storage::disk(self::DISCO)->allFiles());
    }

    public function test_an_http_error_stores_nothing(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response('', 500),
        ]);

        $this->assertSame(1, $this->ejecutarSolo('2000'));
        $this->assertSame(0, Book::count());
        $this->assertSame([], Storage::disk(self::DISCO)->allFiles());
    }

    public function test_an_oversized_download_is_rejected(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response(
                "PK\x03\x04".str_repeat('x', 26 * 1024 * 1024),
                200,
            ),
        ]);

        $this->assertSame(1, $this->ejecutarSolo('2000'));
        $this->assertSame(0, Book::count());
        $this->assertSame([], Storage::disk(self::DISCO)->allFiles());
    }

    /**
     * El caso que motivó la corrección: el archivo ya está en el disco cuando la
     * transacción revienta. Sin limpieza quedaría huérfano para siempre.
     */
    public function test_a_failed_transaction_removes_the_orphan_file(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response($this->epubFalso(), 200),
        ]);

        // Scout indexa dentro de la transacción; esto simula ese fallo sin depender
        // de que Meilisearch esté o no levantado.
        Book::creating(function (): void {
            throw new \RuntimeException('fallo simulado dentro de la transacción');
        });

        $this->assertSame(1, $this->ejecutarSolo('2000'));

        $this->assertSame(0, Book::count(), 'La transacción revierte la fila.');
        $this->assertSame(
            [],
            Storage::disk(self::DISCO)->allFiles(),
            'El EPUB huérfano debe borrarse del disco.',
        );
    }

    // ═══════════════ Lote parcial ═══════════════

    public function test_a_partial_batch_keeps_the_good_one_and_reports_the_bad_one(): void
    {
        Http::fake([
            'www.gutenberg.org/ebooks/2000.epub3.images' => Http::response($this->epubFalso(), 200),
            'www.gutenberg.org/ebooks/17073.epub3.images' => Http::response('', 503),
        ]);

        // Falla uno de los dos: el bueno se conserva y el código de salida delata.
        $this->assertSame(1, $this->ejecutarSolo('2000,17073'));

        $this->assertSame(1, Book::count(), 'El libro correcto sí se crea.');
        $this->assertNotNull(Book::where('slug', 'don-quijote-de-la-mancha')->first());
        $this->assertNull(Book::where('slug', 'la-regenta')->first());
        $this->assertCount(1, Storage::disk(self::DISCO)->allFiles());
    }

    // ═══════════════ Utilidades ═══════════════

    private function ejecutarSolo(string $ids): int
    {
        return $this->correr([
            '--execute' => true,
            '--confirm' => 'SEMBRAR_DOMINIO_PUBLICO',
            '--only' => $ids,
            '--disk' => self::DISCO,
        ]);
    }

    private function registrarComandoDePrueba(SeedPublicDomainLibrary $comando): void
    {
        $this->app->make(Kernel::class)->registerCommand($comando);
    }
}

/** Catálogo deliberadamente ilegal: un autor fallecido después del corte mexicano. */
final class CatalogoIlegalStub extends SeedPublicDomainLibrary
{
    protected $signature = 'charbook:seed-catalogo-ilegal
        {--execute : Escribe de verdad.}
        {--confirm= : Frase exacta.}
        {--disk=r2_books : Disco.}
        {--only= : IDs.}';

    protected function catalogo(): array
    {
        return [
            // Legal, pero no debe sembrarse: el lote entero se aborta.
            ['gutenberg_id' => 2000, 'title' => 'Obra legal', 'author' => 'Autor Antiguo', 'birth_year' => 1500, 'death_year' => 1616, 'nationality' => 'Española', 'year' => 1605, 'categories' => ['Clásicos'], 'description' => 'Legal.'],
            // Fallecido en 1960: protegido en México hasta 2060.
            ['gutenberg_id' => 999999, 'title' => 'Obra protegida', 'author' => 'Autor Reciente', 'birth_year' => 1900, 'death_year' => 1960, 'nationality' => 'Mexicana', 'year' => 1955, 'categories' => ['Clásicos'], 'description' => 'Protegida.'],
        ];
    }
}
