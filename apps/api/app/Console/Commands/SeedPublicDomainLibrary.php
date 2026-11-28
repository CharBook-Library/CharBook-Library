<?php

namespace App\Console\Commands;

use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Siembra el catálogo con clásicos de DOMINIO PÚBLICO verificados uno por uno.
 *
 * Regla legal que aplica este comando (México, que es la jurisdicción de CharBook):
 * la protección es vida + 100 años, PERO las extensiones no fueron retroactivas.
 * En la práctica, un autor fallecido ANTES de 1952 está en dominio público; uno
 * fallecido en 1952 o después puede seguir protegido hasta 2052 o más. Por eso el
 * comando RECHAZA cualquier entrada cuyo autor no cumpla la regla: la guarda vive
 * en el código, no en la buena memoria de quien lo ejecute.
 *
 * Segunda trampa, igual de importante: una traducción es obra derivada con
 * copyright propio. Project Gutenberg veta sus ediciones contra el dominio público
 * de ESTADOS UNIDOS, que NO es la regla mexicana: no comprueba el año de defunción
 * del TRADUCTOR. Por eso cada fila deja escrito si el texto es original en español
 * —sin riesgo de traducción— o si es una traducción cuyo traductor no está
 * verificado para México. El dato queda en la base para que la revisión sea
 * posible; decidir qué hacer con esas obras corresponde al responsable del
 * catálogo, no a este comando.
 */
class SeedPublicDomainLibrary extends Command
{
    protected $signature = 'charbook:seed-public-domain
        {--execute : Escribe de verdad. Sin esta bandera solo simula.}
        {--confirm= : Frase exacta requerida junto con --execute.}
        {--disk=r2_books : Disco donde guardar los EPUB.}
        {--only= : Limita a estos IDs numéricos de Gutenberg, separados por coma.}';

    protected $description = 'Siembra clásicos de dominio público verificados (autor fallecido antes de 1952).';

    /** Frase que hay que teclear para escribir de verdad. */
    private const CONFIRMATION = 'SEMBRAR_DOMINIO_PUBLICO';

    /**
     * Año de corte de la regla mexicana. Un autor fallecido en este año o después
     * NO es de dominio público en México, por muy antiguo que parezca el libro.
     */
    private const MEXICO_PD_CUTOFF_YEAR = 1952;

    /** Un EPUB por debajo de esto no puede ser un libro real. */
    private const MIN_EPUB_BYTES = 1024;

    /**
     * Techo duro de descarga. Los EPUB de Gutenberg rondan 1 MB; 25 MB deja
     * margen de sobra y evita que una respuesta inesperada agote la memoria,
     * porque el cuerpo se carga entero antes de poder inspeccionarlo.
     */
    private const MAX_EPUB_BYTES = 25 * 1024 * 1024;

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');

        if ($execute && $this->option('confirm') !== self::CONFIRMATION) {
            $this->error('Para escribir de verdad hace falta: --execute --confirm='.self::CONFIRMATION);

            return self::FAILURE;
        }

        $disk = (string) $this->option('disk');
        $catalogo = $this->catalogo();

        if ($only = $this->option('only')) {
            $permitidos = array_filter(array_map('trim', explode(',', (string) $only)));
            $catalogo = array_values(array_filter(
                $catalogo,
                fn (array $l) => in_array((string) $l['gutenberg_id'], $permitidos, true),
            ));
        }

        // ── Guarda legal: fail-closed ANTES de tocar red o base de datos ──
        $bloqueados = array_filter(
            $catalogo,
            fn (array $l) => $l['death_year'] === null || $l['death_year'] >= self::MEXICO_PD_CUTOFF_YEAR,
        );

        if ($bloqueados !== []) {
            $this->error('Entradas que INCUMPLEN la regla mexicana (autor fallecido antes de '.self::MEXICO_PD_CUTOFF_YEAR.'):');
            foreach ($bloqueados as $l) {
                $this->line("  · {$l['title']} — {$l['author']} (†".($l['death_year'] ?? 'desconocido').')');
            }
            $this->error('No se sembró nada. Corrige el catálogo antes de continuar.');

            return self::FAILURE;
        }

        $this->info($execute ? '=== SIEMBRA REAL ===' : '=== SIMULACIÓN (nada se escribe) ===');
        $this->line('Disco de archivos: '.$disk);
        $this->line('Base de datos:     '.config('database.connections.'.config('database.default').'.database'));
        $this->line('Libros del lote:   '.count($catalogo));
        $this->newLine();

        $filas = [];
        $creados = $omitidos = $fallidos = 0;

        foreach ($catalogo as $libro) {
            $slug = Str::slug($libro['title']);

            if (Book::withTrashed()->where('slug', $slug)->exists()) {
                $filas[] = [$libro['title'], $libro['author'], '—', 'ya existe'];
                $omitidos++;

                continue;
            }

            if (! $execute) {
                $filas[] = [$libro['title'], $libro['author'].' (†'.$libro['death_year'].')', '—', 'se crearía'];
                $creados++;

                continue;
            }

            try {
                $filas[] = $this->sembrar($libro, $slug, $disk);
                $creados++;
            } catch (\Throwable $e) {
                $filas[] = [$libro['title'], $libro['author'], '—', 'ERROR: '.$e->getMessage()];
                $fallidos++;
            }
        }

        $this->table(['Título', 'Autor', 'Tamaño', 'Resultado'], $filas);
        $this->newLine();
        $this->info("Creados: {$creados} · Omitidos: {$omitidos} · Fallidos: {$fallidos}");

        if (! $execute) {
            $this->newLine();
            $this->comment('Simulación. Para escribir de verdad:');
            $this->comment('  php artisan charbook:seed-public-domain --execute --confirm='.self::CONFIRMATION);
        }

        return $fallidos > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Descarga el EPUB y crea autor, libro y categorías en una transacción.
     *
     * @param  array<string,mixed>  $libro
     * @return list<string>
     */
    private function sembrar(array $libro, string $slug, string $disk): array
    {
        $id = $libro['gutenberg_id'];
        $epubUrl = "https://www.gutenberg.org/ebooks/{$id}.epub3.images";

        $respuesta = Http::timeout(120)->retry(3, 2000)->get($epubUrl);
        if (! $respuesta->successful()) {
            throw new \RuntimeException("descarga HTTP {$respuesta->status()}");
        }

        $contenido = $respuesta->body();
        $bytes = strlen($contenido);

        // Techo duro antes de escribir nada: el cuerpo ya está en memoria, pero al
        // menos no llega al disco ni queda registrado como libro.
        if ($bytes > self::MAX_EPUB_BYTES) {
            throw new \RuntimeException("el archivo excede el máximo permitido ({$bytes} bytes)");
        }

        // Un EPUB es un ZIP: si no empieza por la firma PK, no lo guardamos.
        if ($bytes < self::MIN_EPUB_BYTES || ! str_starts_with($contenido, "PK\x03\x04")) {
            throw new \RuntimeException("el archivo no es un EPUB válido ({$bytes} bytes)");
        }

        $rutaArchivo = "books/dominio-publico/{$slug}.epub";
        Storage::disk($disk)->put($rutaArchivo, $contenido);

        try {
            $this->persistir($libro, $slug, $rutaArchivo, $bytes, $epubUrl, $id);
        } catch (\Throwable $e) {
            // El archivo YA está en el disco pero la fila no existe. Sin esta limpieza
            // quedaría huérfano y una segunda ejecución lo sobreescribiría sin que
            // nadie se enterase. No es hipotético: Scout indexa en Meilisearch de
            // forma SÍNCRONA dentro de la transacción, así que basta con que
            // Meilisearch esté caído para llegar aquí.
            try {
                Storage::disk($disk)->delete($rutaArchivo);
            } catch (\Throwable) {
                // La limpieza es best-effort: el error que importa es el original.
            }

            throw $e;
        }

        return [
            $libro['title'],
            $libro['author'].' (†'.$libro['death_year'].')',
            number_format($bytes / 1024, 0).' KB',
            // El operador debe ver de un vistazo cuáles NO salieron al catálogo.
            self::enCuarentena($libro) ? 'creado · EN CUARENTENA' : 'creado',
        ];
    }

    /**
     * Crea autor, libro y categorías en una sola transacción.
     *
     * @param  array<string,mixed>  $libro
     */
    private function persistir(array $libro, string $slug, string $rutaArchivo, int $bytes, string $epubUrl, int $id): void
    {
        DB::transaction(function () use ($libro, $slug, $rutaArchivo, $bytes, $epubUrl, $id) {
            $autor = Author::firstOrCreate(
                ['name' => $libro['author']],
                [
                    'slug' => Str::slug($libro['author']),
                    'birth_year' => $libro['birth_year'],
                    'death_year' => $libro['death_year'],
                    'nationality' => $libro['nationality'],
                ],
            );

            // Si el autor ya existía sin año de defunción, lo completamos: es el dato
            // que sostiene la legalidad de todo el catálogo.
            if ($autor->death_year === null) {
                $autor->forceFill(['death_year' => $libro['death_year']])->save();
            }

            // UNA sola decisión gobierna los cuatro campos de exposición. Escribir la
            // advertencia en `copyright_holder` no protege de nada: un aviso guardado
            // en la base no impide que nadie lea ni descargue el libro. Si el
            // traductor no está verificado para México, la obra entra en cuarentena.
            $enCuarentena = self::enCuarentena($libro);

            $book = Book::create([
                'title' => $libro['title'],
                'slug' => $slug,
                'description' => $libro['description'],
                'author_id' => $autor->id,
                'cover_url' => "https://www.gutenberg.org/cache/epub/{$id}/pg{$id}.cover.medium.jpg",
                'file_path' => $rutaArchivo,
                'file_url' => $epubUrl,
                'file_type' => 'epub',
                'file_size' => $bytes,
                'access_type' => 'free',
                'price' => 0,
                'language' => 'es',
                'publication_year' => $libro['year'],
                'publisher' => 'Project Gutenberg',
                'copyright_holder' => self::procedencia($libro, $id),
                'is_original' => false,
                // Los cuatro a la vez: despublicada, oculta, no descargable y no
                // destacada. Cualquiera de ellos por separado dejaría una puerta
                // abierta —despublicar sin quitar la descarga, por ejemplo—.
                'is_published' => ! $enCuarentena,
                'is_hidden' => $enCuarentena,
                'allow_download' => ! $enCuarentena,
                'is_featured' => ! $enCuarentena && ($libro['featured'] ?? false),
            ]);

            $ids = [];
            foreach ($libro['categories'] as $nombre) {
                $ids[] = Category::firstOrCreate(
                    ['name' => $nombre],
                    ['slug' => Str::slug($nombre)],
                )->id;
            }
            $book->syncCategoriesAndReindex($ids);
        });
    }

    /**
     * ÚNICA definición de «esta obra no puede salir al público».
     *
     * Una traducción es obra derivada con copyright propio, y Project Gutenberg veta
     * contra el dominio público de Estados Unidos, no contra la regla mexicana: el
     * año de defunción del traductor no está verificado. Mientras no lo esté, la obra
     * se trata como no apta para publicar.
     *
     * Vive en un solo sitio a propósito: el estado del libro y el texto de la
     * advertencia se derivan de aquí, así que no pueden contradecirse.
     *
     * @param  array<string,mixed>  $libro
     */
    private static function enCuarentena(array $libro): bool
    {
        return (bool) ($libro['translated'] ?? false);
    }

    /**
     * Procedencia legal escrita en la propia fila: si alguien reclama, la defensa
     * —o el riesgo conocido— está en la base de datos y no en la memoria de nadie.
     *
     * @param  array<string,mixed>  $libro
     */
    private static function procedencia(array $libro, int $id): string
    {
        $base = sprintf(
            'Dominio público · %s (†%d) · fuente: Project Gutenberg #%d',
            $libro['author'],
            $libro['death_year'],
            $id,
        );

        // Distinción deliberada: el año de defunción del AUTOR está verificado y es
        // el que sostiene la legalidad. El del TRADUCTOR no lo está, y una traducción
        // es obra derivada con copyright propio bajo la misma regla mexicana.
        return $base.(self::enCuarentena($libro)
            ? ' · traducción al español: TRADUCTOR NO VERIFICADO para México · EN CUARENTENA, pendiente de revisión'
            : ' · escrita originalmente en español (sin traducción de por medio)');
    }

    /**
     * Catálogo verificado uno por uno contra la API de Project Gutenberg:
     * ID, título, idioma (todos `es`) y año de defunción del autor.
     *
     * `protected` a propósito: permite que una prueba lo sustituya por un catálogo
     * corrupto y demuestre que la guarda legal rechaza ANTES de tocar red o base.
     *
     * @return list<array<string,mixed>>
     */
    protected function catalogo(): array
    {
        return [
            // ── Escritos originalmente en español: sin traducción de por medio ──
            ['gutenberg_id' => 2000, 'title' => 'Don Quijote de la Mancha', 'author' => 'Miguel de Cervantes Saavedra', 'birth_year' => 1547, 'death_year' => 1616, 'nationality' => 'Española', 'year' => 1605, 'featured' => true, 'categories' => ['Clásicos', 'Ficción', 'Aventura'], 'description' => 'La obra cumbre de la literatura española. Un hidalgo enloquecido por los libros de caballerías sale al campo a deshacer entuertos con su escudero Sancho Panza.'],
            ['gutenberg_id' => 17073, 'title' => 'La Regenta', 'author' => 'Leopoldo Alas «Clarín»', 'birth_year' => 1852, 'death_year' => 1901, 'nationality' => 'Española', 'year' => 1885, 'categories' => ['Clásicos', 'Ficción', 'Drama'], 'description' => 'Ana Ozores se ahoga en la asfixiante Vetusta provinciana, entre un marido mayor, un confesor posesivo y un seductor. La gran novela realista española.'],
            ['gutenberg_id' => 17013, 'title' => 'Fortunata y Jacinta', 'author' => 'Benito Pérez Galdós', 'birth_year' => 1843, 'death_year' => 1920, 'nationality' => 'Española', 'year' => 1887, 'featured' => true, 'categories' => ['Clásicos', 'Ficción', 'Drama'], 'description' => 'Dos mujeres unidas por el mismo hombre y separadas por la clase social, en el Madrid del XIX retratado calle por calle.'],
            ['gutenberg_id' => 17340, 'title' => 'Marianela', 'author' => 'Benito Pérez Galdós', 'birth_year' => 1843, 'death_year' => 1920, 'nationality' => 'Española', 'year' => 1878, 'categories' => ['Clásicos', 'Ficción', 'Romance'], 'description' => 'Una muchacha pobre y fea guía a un ciego que la ama sin haberla visto nunca. Entonces llega el médico que puede devolverle la vista.'],
            ['gutenberg_id' => 49836, 'title' => 'Niebla', 'author' => 'Miguel de Unamuno', 'birth_year' => 1864, 'death_year' => 1936, 'nationality' => 'Española', 'year' => 1914, 'categories' => ['Clásicos', 'Filosofía', 'Ficción'], 'description' => 'Augusto Pérez descubre que es un personaje de ficción y viaja a Salamanca para discutirlo con su autor. Metaficción medio siglo antes de que se pusiera de moda.'],
            ['gutenberg_id' => 26983, 'title' => 'Sangre y arena', 'author' => 'Vicente Blasco Ibáñez', 'birth_year' => 1867, 'death_year' => 1928, 'nationality' => 'Española', 'year' => 1908, 'categories' => ['Clásicos', 'Drama', 'Ficción'], 'description' => 'El ascenso y la caída de un torero, y la multitud que lo aclama hasta el día en que deja de hacerlo.'],
            ['gutenberg_id' => 13507, 'title' => 'Cuentos de amor de locura y de muerte', 'author' => 'Horacio Quiroga', 'birth_year' => 1878, 'death_year' => 1937, 'nationality' => 'Uruguaya', 'year' => 1917, 'featured' => true, 'categories' => ['Terror', 'Ficción', 'Misterio'], 'description' => 'La selva de Misiones como escenario de relatos brutales y perfectos. El maestro latinoamericano del cuento breve.'],
            ['gutenberg_id' => 21282, 'title' => 'Tradiciones peruanas', 'author' => 'Ricardo Palma', 'birth_year' => 1833, 'death_year' => 1919, 'nationality' => 'Peruana', 'year' => 1872, 'categories' => ['Clásicos', 'Historia', 'Ficción'], 'description' => 'Historia, chisme colonial y humor limeño en el género que Palma inventó para el español de América.'],
            ['gutenberg_id' => 55514, 'title' => 'Cuentos de amor', 'author' => 'Emilia Pardo Bazán', 'birth_year' => 1852, 'death_year' => 1921, 'nationality' => 'Española', 'year' => 1898, 'featured' => true, 'categories' => ['Romance', 'Ficción', 'Clásicos'], 'description' => 'La condesa de Pardo Bazán disecciona el amor sin una gota de sentimentalismo. Uno de los libros en español más descargados del mundo.'],
            ['gutenberg_id' => 52597, 'title' => 'Insolación y Morriña', 'author' => 'Emilia Pardo Bazán', 'birth_year' => 1852, 'death_year' => 1921, 'nationality' => 'Española', 'year' => 1889, 'categories' => ['Romance', 'Clásicos', 'Ficción'], 'description' => 'Dos historias amorosas que escandalizaron a la España de su tiempo por contar el deseo femenino sin pedir perdón.'],
            ['gutenberg_id' => 68525, 'title' => 'Poesías completas de Antonio Machado', 'author' => 'Antonio Machado', 'birth_year' => 1875, 'death_year' => 1939, 'nationality' => 'Española', 'year' => 1917, 'categories' => ['Poesía', 'Clásicos'], 'description' => 'Campos de Castilla, Soledades y el resto de la obra del poeta que convirtió el camino en metáfora de todo.'],
            ['gutenberg_id' => 67676, 'title' => 'Obras completas de Fígaro', 'author' => 'Mariano José de Larra', 'birth_year' => 1809, 'death_year' => 1837, 'nationality' => 'Española', 'year' => 1835, 'categories' => ['Clásicos', 'Historia'], 'description' => 'Los artículos de costumbres más afilados del romanticismo español. «Vuelva usted mañana» sigue describiendo cualquier trámite.'],
            ['gutenberg_id' => 10825, 'title' => 'La Navidad en las Montañas', 'author' => 'Ignacio Manuel Altamirano', 'birth_year' => 1834, 'death_year' => 1893, 'nationality' => 'Mexicana', 'year' => 1871, 'categories' => ['Clásicos', 'Ficción'], 'description' => 'Una nochebuena en un pueblo de la sierra mexicana, contada por uno de los fundadores de la literatura nacional.'],
            ['gutenberg_id' => 74087, 'title' => 'Obras selectas de Sor Juana Inés de la Cruz', 'author' => 'Sor Juana Inés de la Cruz', 'birth_year' => 1651, 'death_year' => 1695, 'nationality' => 'Mexicana', 'year' => 1689, 'featured' => true, 'categories' => ['Poesía', 'Clásicos', 'Filosofía'], 'description' => 'La monja jerónima que defendió el derecho de las mujeres a estudiar, con la mejor pluma del barroco americano.'],

            // ── Traducidos, con traducción ya libre y vetada por Project Gutenberg ──
            ['gutenberg_id' => 61851, 'translated' => true, 'title' => 'El crimen y el castigo', 'author' => 'Fiódor Dostoyevski', 'birth_year' => 1821, 'death_year' => 1881, 'nationality' => 'Rusa', 'year' => 1866, 'featured' => true, 'categories' => ['Clásicos', 'Misterio', 'Drama'], 'description' => 'Raskólnikov mata a una usurera para probar que está por encima de la moral común, y descubre que el castigo empieza mucho antes que la condena.'],
            ['gutenberg_id' => 57303, 'translated' => true, 'title' => 'La Divina Comedia', 'author' => 'Dante Alighieri', 'birth_year' => 1265, 'death_year' => 1321, 'nationality' => 'Italiana', 'year' => 1320, 'categories' => ['Clásicos', 'Poesía'], 'description' => 'El viaje por el Infierno, el Purgatorio y el Paraíso que fijó para siempre la imaginación occidental del más allá.'],
            ['gutenberg_id' => 45438, 'translated' => true, 'title' => 'La isla del tesoro', 'author' => 'Robert Louis Stevenson', 'birth_year' => 1850, 'death_year' => 1894, 'nationality' => 'Escocesa', 'year' => 1883, 'featured' => true, 'categories' => ['Aventura', 'Infantil', 'Clásicos'], 'description' => 'Un mapa, un mozo de posada y John Silver el Largo. La novela que inventó a los piratas tal y como los imaginamos.'],
            ['gutenberg_id' => 62627, 'translated' => true, 'title' => 'El extraño caso del Doctor Jekyll y el señor Hyde', 'author' => 'Robert Louis Stevenson', 'birth_year' => 1850, 'death_year' => 1894, 'nationality' => 'Escocesa', 'year' => 1886, 'categories' => ['Terror', 'Misterio', 'Clásicos'], 'description' => 'Un médico respetable fabrica la poción que libera al monstruo que lleva dentro. El relato que dio nombre a la doble personalidad.'],
            ['gutenberg_id' => 58221, 'translated' => true, 'title' => 'La Odisea', 'author' => 'Homero', 'birth_year' => -750, 'death_year' => -650, 'nationality' => 'Griega', 'year' => -800, 'featured' => true, 'categories' => ['Clásicos', 'Aventura', 'Poesía'], 'description' => 'Diez años tardó la guerra y diez más el regreso. El viaje de Ulises a Ítaca, el molde de todos los viajes que se han contado después.'],
            ['gutenberg_id' => 61887, 'translated' => true, 'title' => 'Una historia de dos ciudades', 'author' => 'Charles Dickens', 'birth_year' => 1812, 'death_year' => 1870, 'nationality' => 'Inglesa', 'year' => 1859, 'categories' => ['Clásicos', 'Historia', 'Drama'], 'description' => 'Londres y París durante la Revolución Francesa, y un sacrificio final que es de los más citados de la literatura.'],
            ['gutenberg_id' => 74908, 'translated' => true, 'title' => 'Cuentos escogidos de Maupassant', 'author' => 'Guy de Maupassant', 'birth_year' => 1850, 'death_year' => 1893, 'nationality' => 'Francesa', 'year' => 1885, 'categories' => ['Ficción', 'Clásicos', 'Misterio'], 'description' => 'El maestro francés del relato corto: finales que giran en la última línea y dejan al lector recolocándolo todo.'],
            ['gutenberg_id' => 46196, 'translated' => true, 'title' => 'Cuentos Clásicos del Norte', 'author' => 'Edgar Allan Poe', 'birth_year' => 1809, 'death_year' => 1849, 'nationality' => 'Estadounidense', 'year' => 1840, 'featured' => true, 'categories' => ['Terror', 'Misterio', 'Clásicos'], 'description' => 'Una antología con lo mejor de Poe y otros narradores del norte: el origen del terror psicológico y del relato detectivesco.'],
            ['gutenberg_id' => 66285, 'translated' => true, 'title' => 'Salambó', 'author' => 'Gustave Flaubert', 'birth_year' => 1821, 'death_year' => 1880, 'nationality' => 'Francesa', 'year' => 1862, 'categories' => ['Clásicos', 'Historia', 'Aventura'], 'description' => 'Cartago tras las guerras púnicas: mercenarios sublevados, una sacerdotisa y una de las novelas históricas más suntuosas jamás escritas.'],
        ];
    }
}
