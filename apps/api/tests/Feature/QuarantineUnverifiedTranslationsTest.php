<?php

namespace Tests\Feature;

use App\Console\Commands\QuarantineUnverifiedTranslations;
use App\Console\Commands\SeedPublicDomainLibrary;
use App\Models\Author;
use App\Models\Book;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Tests\TestCase;

/**
 * Todo ocurre en SQLite :memory: con Storage::fake y el motor `collection` de
 * Scout (phpunit.xml fija SCOUT_DRIVER=collection). Nunca se toca PostgreSQL,
 * R2, Meilisearch ni internet.
 */
class QuarantineUnverifiedTranslationsTest extends TestCase
{
    use RefreshDatabase;

    private const DISCO = QuarantineUnverifiedTranslations::BACKUP_DISK;

    private const OK = QuarantineUnverifiedTranslations::CONFIRM_QUARANTINE;

    private const OK_RESTORE = QuarantineUnverifiedTranslations::CONFIRM_RESTORE;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(self::DISCO);
    }

    // ═══════════════ Utilidades ═══════════════

    /** Las nueve identidades, derivadas del catálogo vivo igual que el comando. */
    private function identidades(): array
    {
        $catalogo = (new \ReflectionMethod(SeedPublicDomainLibrary::class, 'catalogo'))
            ->invoke(new SeedPublicDomainLibrary);

        $salida = [];
        foreach ($catalogo as $l) {
            if (($l['translated'] ?? false) !== true) {
                continue;
            }
            $id = (int) $l['gutenberg_id'];
            $slug = Str::slug($l['title']);
            $salida[$slug] = [
                'slug' => $slug,
                'gutenberg_id' => $id,
                'title' => $l['title'],
                'author' => $l['author'],
                'featured' => (bool) ($l['featured'] ?? false),
                'file_path' => "books/dominio-publico/{$slug}.epub",
                'cover_url' => "https://www.gutenberg.org/cache/epub/{$id}/pg{$id}.cover.medium.jpg",
                'anterior' => sprintf(
                    'Dominio público · %s (†%d) · fuente: Project Gutenberg #%d',
                    $l['author'], $l['death_year'], $id,
                ),
            ];
        }

        return $salida;
    }

    private function objetivoTexto(array $ident): string
    {
        return $ident['anterior']
            .' · traducción al español: '.QuarantineUnverifiedTranslations::WARN_TRANSLATOR
            .' · '.QuarantineUnverifiedTranslations::WARN_QUARANTINE;
    }

    /** Siembra las nueve filas en el estado anterior (publicadas y visibles). */
    private function sembrarNueve(array $sobrescribir = []): array
    {
        $creados = [];
        foreach ($this->identidades() as $slug => $ident) {
            $autor = Author::firstOrCreate(
                ['name' => $ident['author']],
                ['slug' => Str::slug($ident['author'])],
            );

            $creados[$slug] = Book::create(array_merge([
                'title' => $ident['title'],
                'slug' => $slug,
                'description' => 'x',
                'author_id' => $autor->id,
                'cover_url' => $ident['cover_url'],
                'file_path' => $ident['file_path'],
                'file_type' => 'epub',
                'file_size' => 1000,
                'access_type' => 'free',
                'language' => 'es',
                'copyright_holder' => $ident['anterior'],
                'is_published' => true,
                'is_hidden' => false,
                'allow_download' => true,
                'is_featured' => $ident['featured'],
            ], $sobrescribir[$slug] ?? []));
        }

        return $creados;
    }

    private function correr(array $opciones = []): int
    {
        return $this->artisan('charbook:quarantine-unverified-translations', $opciones)->run();
    }

    private function ejecutar(): int
    {
        return $this->correr(['--execute' => true, '--confirm' => self::OK]);
    }

    private function respaldos(): array
    {
        return Storage::disk(self::DISCO)->files(QuarantineUnverifiedTranslations::BACKUP_DIR);
    }

    // ═══════════════ 1-3: dry-run y confirmación ═══════════════

    public function test_dry_run_writes_nothing(): void
    {
        $this->sembrarNueve();

        $this->assertSame(0, $this->correr());

        $this->assertSame(9, Book::where('is_published', true)->count(), 'Nada se despublica.');
        $this->assertSame([], $this->respaldos(), 'La simulación no crea respaldo.');
        $this->assertSame(0, DB::table('admin_audit_logs')->count(), 'Ni auditoría.');
    }

    public function test_execute_without_confirmation_is_refused(): void
    {
        $this->sembrarNueve();

        $this->assertSame(1, $this->correr(['--execute' => true]));
        $this->assertSame(9, Book::where('is_published', true)->count());
        $this->assertSame([], $this->respaldos());
    }

    public function test_execute_with_a_wrong_or_partial_phrase_is_refused(): void
    {
        $this->sembrarNueve();

        foreach (['CUARENTENA', 'cuarentena_traducciones', self::OK.'X', self::OK_RESTORE] as $frase) {
            $this->assertSame(1, $this->correr(['--execute' => true, '--confirm' => $frase]), "frase: {$frase}");
        }

        $this->assertSame(9, Book::where('is_published', true)->count());
        $this->assertSame([], $this->respaldos());
    }

    // ═══════════════ 4-10: guardas fail-closed ═══════════════

    public function test_a_missing_row_aborts_the_whole_batch(): void
    {
        $libros = $this->sembrarNueve();
        $libros['salambo']->forceDelete();

        $this->assertSame(1, $this->ejecutar());
        $this->assertSame(8, Book::where('is_published', true)->count(), 'Ninguna de las restantes se toca.');
        $this->assertSame([], $this->respaldos());
    }

    /**
     * El duplicado de slug NO puede llegar a existir: `books.slug` tiene índice
     * UNIQUE, así que el motor lo rechaza antes que ninguna guarda de aplicación.
     * Se comprueba esa barrera real en vez de simular un escenario imposible; la
     * guarda del comando queda como defensa redundante para una base heredada.
     */
    public function test_the_database_itself_makes_a_duplicate_slug_impossible(): void
    {
        $this->sembrarNueve();

        $fila = (array) DB::table('books')->where('slug', 'la-odisea')->first();
        unset($fila['id']);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('books')->insert($fila);
    }

    public function test_a_soft_deleted_row_aborts(): void
    {
        $libros = $this->sembrarNueve();
        $libros['la-odisea']->delete();

        $this->assertSame(1, $this->ejecutar());
        $this->assertSame(8, Book::where('is_published', true)->count());
        $this->assertSame([], $this->respaldos());
    }

    public function test_a_wrong_title_aborts(): void
    {
        $libros = $this->sembrarNueve();
        $libros['salambo']->forceFill(['title' => 'Otro título'])->save();

        $this->assertSame(1, $this->ejecutar());
        $this->assertSame([], $this->respaldos());
    }

    public function test_a_wrong_author_aborts(): void
    {
        $libros = $this->sembrarNueve();
        $otro = Author::create(['name' => 'Autor Impostor', 'slug' => 'autor-impostor']);
        $libros['salambo']->forceFill(['author_id' => $otro->id])->save();

        $this->assertSame(1, $this->ejecutar());
        $this->assertSame([], $this->respaldos());
    }

    public function test_a_wrong_file_path_aborts(): void
    {
        $libros = $this->sembrarNueve();
        $libros['la-odisea']->forceFill(['file_path' => 'books/otra/ruta.epub'])->save();

        $this->assertSame(1, $this->ejecutar());
        $this->assertSame([], $this->respaldos());
    }

    public function test_an_unexpected_copyright_holder_aborts(): void
    {
        $libros = $this->sembrarNueve();
        $libros['salambo']->forceFill(['copyright_holder' => 'Editorial Cualquiera, 1998'])->save();

        $this->assertSame(1, $this->ejecutar());
        $this->assertSame([], $this->respaldos());
    }

    public function test_a_partial_state_aborts_without_touching_anything(): void
    {
        $libros = $this->sembrarNueve();
        // Despublicada pero todavía descargable: exactamente la mezcla peligrosa.
        $libros['la-odisea']->forceFill(['is_published' => false, 'allow_download' => true])->save();

        $this->assertSame(1, $this->ejecutar());

        $this->assertTrue((bool) $libros['salambo']->fresh()->is_published, 'El resto queda intacto.');
        $this->assertSame([], $this->respaldos());
        $this->assertSame(0, DB::table('admin_audit_logs')->count());
    }

    // ═══════════════ 11-16: el camino correcto ═══════════════

    public function test_the_nine_are_quarantined_on_every_axis(): void
    {
        $this->sembrarNueve();

        $this->assertSame(0, $this->ejecutar());

        foreach ($this->identidades() as $slug => $ident) {
            $libro = Book::where('slug', $slug)->firstOrFail();

            $this->assertFalse((bool) $libro->is_published, "{$slug}: publicada");
            $this->assertTrue((bool) $libro->is_hidden, "{$slug}: no oculta");
            $this->assertFalse((bool) $libro->allow_download, "{$slug}: descargable");
            $this->assertFalse((bool) $libro->is_featured, "{$slug}: destacada");
            $this->assertFalse($libro->shouldBeSearchable(), "{$slug}: indexable");

            $this->assertStringContainsString(
                QuarantineUnverifiedTranslations::WARN_TRANSLATOR, $libro->copyright_holder, $slug);
            $this->assertStringContainsString(
                QuarantineUnverifiedTranslations::WARN_QUARANTINE, $libro->copyright_holder, $slug);
            $this->assertSame($this->objetivoTexto($ident), $libro->copyright_holder, $slug);
        }

        $this->assertSame(0, Book::publiclyVisible()->count(), 'Ninguna queda visible.');
    }

    public function test_it_preserves_identity_categories_paths_and_counters(): void
    {
        $libros = $this->sembrarNueve();
        $odisea = $libros['la-odisea'];
        $odisea->forceFill(['views_count' => 42, 'total_readings_count' => 77, 'downloads_count' => 5])->save();

        $antes = Book::where('slug', 'la-odisea')->firstOrFail()->only([
            'title', 'slug', 'author_id', 'cover_url', 'file_path', 'file_size',
            'access_type', 'language', 'views_count', 'total_readings_count',
            'downloads_count', 'created_at',
        ]);

        $this->assertSame(0, $this->ejecutar());

        $despues = Book::where('slug', 'la-odisea')->firstOrFail()->only(array_keys($antes));
        $this->assertEquals($antes, $despues, 'Solo deben cambiar los cinco campos de cuarentena.');
    }

    /**
     * El caso real de books.id=24: `BookViewService` movió `updated_at` al contar
     * lecturas. Eso NO debe convertirla en conflicto ni excluirla.
     */
    public function test_a_row_with_a_later_updated_at_from_view_counting_is_still_quarantined(): void
    {
        $libros = $this->sembrarNueve();
        $poe = $libros['cuentos-clasicos-del-norte'];

        // Se simula el incremento tal y como lo hace BookViewService: por Query
        // Builder, moviendo updated_at media hora después de la creación.
        DB::table('books')->where('id', $poe->id)->update([
            'views_count' => 1,
            'total_readings_count' => 1,
            'updated_at' => $poe->created_at->copy()->addMinutes(31),
        ]);

        $this->assertSame(0, $this->ejecutar(), 'updated_at posterior no puede bloquear.');

        $fresco = $poe->fresh();
        $this->assertFalse((bool) $fresco->is_published);
        $this->assertTrue((bool) $fresco->is_hidden);
        $this->assertSame(1, (int) $fresco->views_count, 'El contador se conserva.');
        $this->assertSame(1, (int) $fresco->total_readings_count, 'Y el de lecturas también.');
    }

    // ═══════════════ 17-18: idempotencia ═══════════════

    public function test_a_second_run_is_a_no_op_and_writes_no_new_backup(): void
    {
        $this->sembrarNueve();
        $this->assertSame(0, $this->ejecutar());

        $respaldosTrasPrimera = $this->respaldos();
        $auditoriasTrasPrimera = DB::table('admin_audit_logs')->count();
        $tocadoAntes = Book::where('slug', 'la-odisea')->value('updated_at');

        $this->assertSame(0, $this->ejecutar());

        $this->assertSame($respaldosTrasPrimera, $this->respaldos(), 'No se crea un segundo respaldo.');
        $this->assertSame($auditoriasTrasPrimera, DB::table('admin_audit_logs')->count(), 'Ni más auditoría.');
        $this->assertEquals($tocadoAntes, Book::where('slug', 'la-odisea')->value('updated_at'),
            'No se mueve updated_at de una fila que ya estaba bien.');
    }

    public function test_a_mixed_batch_only_writes_the_pending_rows(): void
    {
        $libros = $this->sembrarNueve();
        $identidades = $this->identidades();

        // Tres ya corregidas a mano, exactamente en el estado objetivo.
        foreach (['salambo', 'la-odisea', 'la-divina-comedia'] as $slug) {
            $libros[$slug]->forceFill([
                'is_published' => false, 'is_hidden' => true, 'allow_download' => false,
                'is_featured' => false, 'copyright_holder' => $this->objetivoTexto($identidades[$slug]),
            ])->save();
        }
        $yaTocado = Book::where('slug', 'salambo')->value('updated_at');

        $this->assertSame(0, $this->ejecutar());

        $this->assertSame(9, Book::where('is_published', false)->where('is_hidden', true)->count());
        $this->assertEquals($yaTocado, Book::where('slug', 'salambo')->value('updated_at'),
            'La ya corregida no se reescribe.');

        $respaldo = json_decode(Storage::disk(self::DISCO)->get($this->respaldos()[0]), true);
        $this->assertCount(9, $respaldo['rows'], 'El respaldo cubre las nueve, no solo las pendientes.');
        $this->assertSame(6, DB::table('admin_audit_logs')->count(), 'Solo se auditan las seis escritas.');
    }

    // ═══════════════ 19-22: respaldo y rollback ═══════════════

    public function test_the_backup_holds_the_nine_previous_states(): void
    {
        $this->sembrarNueve();
        $identidades = $this->identidades();

        $this->assertSame(0, $this->ejecutar());

        $ficheros = $this->respaldos();
        $this->assertCount(1, $ficheros);

        $respaldo = json_decode(Storage::disk(self::DISCO)->get($ficheros[0]), true);
        $this->assertSame(QuarantineUnverifiedTranslations::BACKUP_FORMAT, $respaldo['format_version']);
        $this->assertSame(config('database.connections.'.config('database.default').'.database'), $respaldo['database']);
        $this->assertCount(9, $respaldo['rows']);

        foreach ($respaldo['rows'] as $fila) {
            $ident = $identidades[$fila['slug']];
            $this->assertTrue($fila['is_published'], 'Guarda el estado ANTERIOR, no el nuevo.');
            $this->assertFalse($fila['is_hidden']);
            $this->assertTrue($fila['allow_download']);
            $this->assertSame($ident['anterior'], $fila['copyright_holder']);
            $this->assertArrayHasKey('state_hash', $fila);
            $this->assertArrayHasKey('views_count', $fila);
            $this->assertArrayHasKey('total_readings_count', $fila);
            $this->assertArrayHasKey('downloads_count', $fila);
        }
    }

    public function test_a_failing_backup_leaves_every_row_untouched(): void
    {
        $this->sembrarNueve();

        // Un fichero donde el comando espera un directorio hace fallar la escritura.
        Storage::disk(self::DISCO)->put(QuarantineUnverifiedTranslations::BACKUP_DIR, 'soy un fichero');

        $codigo = $this->ejecutar();

        $this->assertSame(1, $codigo, 'Si el respaldo falla, el comando falla.');
        $this->assertSame(9, Book::where('is_published', true)->count(), 'Cero filas modificadas.');
        $this->assertSame(0, DB::table('admin_audit_logs')->count());
    }

    public function test_a_failure_inside_the_transaction_rolls_everything_back(): void
    {
        $this->sembrarNueve();

        // Revienta al guardar el tercer libro: la transacción debe revertir los dos
        // anteriores en lugar de dejar el lote a medias.
        $guardados = 0;
        Book::updating(function () use (&$guardados): void {
            if (++$guardados === 3) {
                throw new \RuntimeException('fallo simulado dentro de la transacción');
            }
        });

        try {
            $this->ejecutar();
        } catch (\Throwable) {
            // El comando propaga; lo que importa es el estado final.
        } finally {
            Book::flushEventListeners();
        }

        $this->assertSame(9, Book::where('is_published', true)->count(),
            'Ninguna fila puede quedar en cuarentena si la transacción falló.');
        $this->assertSame(0, DB::table('admin_audit_logs')->count(),
            'La auditoría se revierte con la transacción.');
    }

    // ═══════════════ 23: auditoría ═══════════════

    public function test_it_audits_before_and_after_for_each_book(): void
    {
        $this->sembrarNueve();

        $this->assertSame(0, $this->ejecutar());

        $eventos = DB::table('admin_audit_logs')
            ->where('action', 'catalog.quarantine_unverified_translation')->get();
        $this->assertCount(9, $eventos);

        $uno = $eventos->firstWhere('entity_label', 'La Odisea');
        $this->assertNotNull($uno);
        $this->assertSame('book', $uno->entity_type);
        $this->assertNotNull($uno->entity_id);

        $cambios = json_decode($uno->changes, true);
        $this->assertTrue($cambios['before']['is_published'], 'Antes estaba publicada.');
        $this->assertFalse($cambios['after']['is_published'], 'Después no.');
        $this->assertFalse($cambios['before']['is_hidden']);
        $this->assertTrue($cambios['after']['is_hidden']);
        $this->assertNotSame($cambios['before']['state_hash'], $cambios['after']['state_hash']);
        $this->assertStringContainsString(
            QuarantineUnverifiedTranslations::WARN_TRANSLATOR, $cambios['after']['copyright_holder']);
    }

    // ═══════════════ 24-26: Scout ═══════════════

    public function test_scout_removal_is_limited_to_the_nine(): void
    {
        $this->sembrarNueve();

        $ajena = Book::create([
            'title' => 'Obra Ajena', 'slug' => 'obra-ajena', 'description' => 'x',
            'author_id' => Author::first()->id, 'file_type' => 'epub', 'access_type' => 'free',
            'language' => 'es', 'is_published' => true, 'is_hidden' => false, 'allow_download' => true,
        ]);

        $retirados = [];
        $motor = \Mockery::mock(Engine::class);
        $motor->shouldReceive('delete')->andReturnUsing(function ($modelos) use (&$retirados): void {
            foreach ($modelos as $m) {
                $retirados[] = $m->slug;
            }
        });
        $motor->shouldIgnoreMissing();
        $this->app->make(EngineManager::class)->extend('espia', fn () => $motor);
        config(['scout.driver' => 'espia']);

        $this->assertSame(0, $this->ejecutar());

        $esperados = array_keys($this->identidades());
        sort($esperados);
        sort($retirados);
        $this->assertSame($esperados, $retirados, 'Solo los nueve salen del índice.');
        $this->assertNotContains('obra-ajena', $retirados);
        $this->assertTrue((bool) $ajena->fresh()->is_published, 'La obra ajena ni se toca.');
    }

    public function test_a_scout_failure_keeps_the_quarantine_and_returns_failure(): void
    {
        $this->sembrarNueve();

        $motor = \Mockery::mock(Engine::class);
        $motor->shouldReceive('delete')->andThrow(new \RuntimeException('meilisearch caído'));
        $motor->shouldIgnoreMissing();
        $this->app->make(EngineManager::class)->extend('roto', fn () => $motor);
        config(['scout.driver' => 'roto']);

        $this->assertSame(1, $this->ejecutar(), 'Scout falla, el comando falla.');

        $this->assertSame(9, Book::where('is_published', false)->where('is_hidden', true)->count(),
            'PostgreSQL SE QUEDA en cuarentena: revertir sería peor.');
    }

    public function test_a_second_run_retries_scout_without_rewriting_the_database(): void
    {
        $this->sembrarNueve();

        $motor = \Mockery::mock(Engine::class);
        $motor->shouldReceive('delete')->once()->andThrow(new \RuntimeException('caído'));
        $motor->shouldIgnoreMissing();
        $this->app->make(EngineManager::class)->extend('intermitente', fn () => $motor);
        config(['scout.driver' => 'intermitente']);

        $this->assertSame(1, $this->ejecutar());
        $tocado = Book::where('slug', 'la-odisea')->value('updated_at');
        $respaldos = $this->respaldos();

        // Segunda pasada con el motor ya sano.
        $sano = \Mockery::mock(Engine::class);
        $sano->shouldReceive('delete')->once();
        $sano->shouldIgnoreMissing();
        $this->app->make(EngineManager::class)->extend('sano', fn () => $sano);
        config(['scout.driver' => 'sano']);

        $this->assertSame(0, $this->ejecutar(), 'La segunda pasada completa la limpieza.');
        $this->assertEquals($tocado, Book::where('slug', 'la-odisea')->value('updated_at'),
            'Sin reescribir la base.');
        $this->assertSame($respaldos, $this->respaldos(), 'Y sin un respaldo nuevo.');
    }

    // ═══════════════ 27-30: restauración ═══════════════

    public function test_restore_brings_back_exactly_the_five_fields(): void
    {
        $libros = $this->sembrarNueve();
        $libros['la-odisea']->forceFill(['views_count' => 9, 'downloads_count' => 3])->save();
        $identidades = $this->identidades();

        $this->assertSame(0, $this->ejecutar());
        $respaldo = $this->respaldos()[0];

        $codigo = $this->correr([
            '--restore' => $respaldo, '--execute' => true, '--confirm' => self::OK_RESTORE,
        ]);
        $this->assertSame(0, $codigo);

        foreach ($identidades as $slug => $ident) {
            $libro = Book::where('slug', $slug)->firstOrFail();
            $this->assertTrue((bool) $libro->is_published, "{$slug}: no se republicó");
            $this->assertFalse((bool) $libro->is_hidden);
            $this->assertTrue((bool) $libro->allow_download);
            $this->assertSame($ident['featured'], (bool) $libro->is_featured, "{$slug}: featured original");
            $this->assertSame($ident['anterior'], $libro->copyright_holder);
        }
    }

    public function test_restore_preserves_counters(): void
    {
        $libros = $this->sembrarNueve();
        $libros['la-odisea']->forceFill(['views_count' => 9, 'total_readings_count' => 14, 'downloads_count' => 3])->save();

        $this->assertSame(0, $this->ejecutar());
        $this->correr(['--restore' => $this->respaldos()[0], '--execute' => true, '--confirm' => self::OK_RESTORE]);

        $odisea = Book::where('slug', 'la-odisea')->firstOrFail();
        $this->assertSame(9, (int) $odisea->views_count);
        $this->assertSame(14, (int) $odisea->total_readings_count);
        $this->assertSame(3, (int) $odisea->downloads_count);
    }

    public function test_restore_is_idempotent(): void
    {
        $this->sembrarNueve();
        $this->assertSame(0, $this->ejecutar());
        $respaldo = $this->respaldos()[0];

        $this->correr(['--restore' => $respaldo, '--execute' => true, '--confirm' => self::OK_RESTORE]);
        $tocado = Book::where('slug', 'la-odisea')->value('updated_at');

        $this->assertSame(0, $this->correr([
            '--restore' => $respaldo, '--execute' => true, '--confirm' => self::OK_RESTORE,
        ]));
        $this->assertEquals($tocado, Book::where('slug', 'la-odisea')->value('updated_at'),
            'La segunda restauración no reescribe nada.');
    }

    public function test_an_invalid_backup_aborts(): void
    {
        $this->sembrarNueve();
        $this->assertSame(0, $this->ejecutar());

        $disco = Storage::disk(self::DISCO);

        // Versión incompatible.
        $malo = QuarantineUnverifiedTranslations::BACKUP_DIR.'/v99.json';
        $disco->put($malo, json_encode(['format_version' => 99, 'database' => 'x', 'rows' => []]));
        $this->assertSame(1, $this->correr(['--restore' => $malo, '--execute' => true, '--confirm' => self::OK_RESTORE]));

        // Base lógica distinta.
        $otraBase = QuarantineUnverifiedTranslations::BACKUP_DIR.'/otra.json';
        $original = json_decode($disco->get($this->respaldos()[0]), true);
        $disco->put($otraBase, json_encode(array_merge($original, ['database' => 'otra_base'])));
        $this->assertSame(1, $this->correr(['--restore' => $otraBase, '--execute' => true, '--confirm' => self::OK_RESTORE]));

        // Inexistente.
        $this->assertSame(1, $this->correr([
            '--restore' => 'no/existe.json', '--execute' => true, '--confirm' => self::OK_RESTORE,
        ]));

        $this->assertSame(9, Book::where('is_published', false)->count(), 'Nada se restauró.');
    }

    public function test_a_tampered_hash_aborts_the_restore(): void
    {
        $this->sembrarNueve();
        $this->assertSame(0, $this->ejecutar());

        $disco = Storage::disk(self::DISCO);
        $respaldo = json_decode($disco->get($this->respaldos()[0]), true);

        // Alguien edita el JSON a mano para republicar una obra sin tocar su hash.
        $respaldo['rows'][0]['copyright_holder'] = 'Procedencia inventada';
        $alterado = QuarantineUnverifiedTranslations::BACKUP_DIR.'/alterado.json';
        $disco->put($alterado, json_encode($respaldo));

        $this->assertSame(1, $this->correr([
            '--restore' => $alterado, '--execute' => true, '--confirm' => self::OK_RESTORE,
        ]));

        $this->assertSame(9, Book::where('is_published', false)->count(), 'La cuarentena se mantiene.');
    }

    public function test_restore_dry_run_writes_nothing(): void
    {
        $this->sembrarNueve();
        $this->assertSame(0, $this->ejecutar());
        $respaldo = $this->respaldos()[0];

        $this->assertSame(0, $this->correr(['--restore' => $respaldo]));

        $this->assertSame(9, Book::where('is_published', false)->count(), 'La simulación no restaura.');
    }
}
