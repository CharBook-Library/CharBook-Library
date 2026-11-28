<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pone en cuarentena las nueve traducciones que se sembraron ANTES de que
 * `charbook:seed-public-domain` aprendiera a retenerlas.
 *
 * Por qué hace falta: aquel seeder las creó publicadas, visibles y descargables,
 * y la corrección posterior no es retroactiva —el seeder omite slugs existentes—.
 * Estas filas siguen hoy expuestas al público con una procedencia que ni siquiera
 * menciona el riesgo del traductor.
 *
 * Qué NO se toca: los EPUB de R2 se conservan (son material pendiente de revisión,
 * no basura) y tampoco se rozan títulos, slugs, autores, categorías, portadas,
 * rutas, tamaños, idioma, access_type ni contadores de lectura.
 *
 * Sobre `updated_at`: NO sirve como guarda. Se comprobó que `BookViewService::record()`
 * lo mueve al incrementar `views_count` y `total_readings_count` cada vez que alguien
 * abre el libro, así que bloquear por él rechazaría filas perfectamente sanas. La
 * integridad se verifica con un hash de los CINCO campos de cuarentena.
 */
class QuarantineUnverifiedTranslations extends Command
{
    protected $signature = 'charbook:quarantine-unverified-translations
        {--execute : Escribe de verdad. Sin esta bandera solo simula.}
        {--confirm= : Frase exacta requerida junto con --execute.}
        {--restore= : Ruta del respaldo, relativa al disco privado, para revertir.}';

    protected $description = 'Retira del catálogo público las traducciones ya sembradas cuyo traductor no está verificado.';

    public const CONFIRM_QUARANTINE = 'CUARENTENA_TRADUCCIONES';

    public const CONFIRM_RESTORE = 'RESTAURAR_CUARENTENA_TRADUCCIONES';

    /** Disco privado ya existente (storage/app/private). No se crea ninguno nuevo. */
    public const BACKUP_DISK = 'local';

    public const BACKUP_DIR = 'quarantine-backups';

    /** Versión del formato de respaldo; un respaldo de otra versión se rechaza. */
    public const BACKUP_FORMAT = 1;

    public const WARN_TRANSLATOR = 'TRADUCTOR NO VERIFICADO para México';

    public const WARN_QUARANTINE = 'EN CUARENTENA, pendiente de revisión';

    /** Sufijo que el seeder corregido añade hoy a una traducción. */
    private const SUFIJO_CUARENTENA =
        ' · traducción al español: '.self::WARN_TRANSLATOR.' · '.self::WARN_QUARANTINE;

    /** Los cinco campos que definen la exposición pública. Orden estable para el hash. */
    private const CAMPOS = [
        'is_published',
        'is_hidden',
        'allow_download',
        'is_featured',
        'copyright_holder',
    ];

    public function handle(): int
    {
        $ejecutar = (bool) $this->option('execute');
        $restaurar = (string) ($this->option('restore') ?? '');
        $frase = (string) ($this->option('confirm') ?? '');

        $esperada = $restaurar !== '' ? self::CONFIRM_RESTORE : self::CONFIRM_QUARANTINE;

        if ($ejecutar && $frase !== $esperada) {
            $this->error('Para escribir de verdad hace falta: --execute --confirm='.$esperada);

            return self::FAILURE;
        }

        return $restaurar !== ''
            ? $this->restaurar($restaurar, $ejecutar)
            : $this->poner_en_cuarentena($ejecutar);
    }

    // ═══════════════════════ Cuarentena ═══════════════════════

    private function poner_en_cuarentena(bool $ejecutar): int
    {
        $identidades = $this->identidades();

        $this->info($ejecutar ? '=== CUARENTENA REAL ===' : '=== SIMULACIÓN (nada se escribe) ===');
        $this->line('Base de datos: '.$this->baseLogica());
        $this->line('Traducciones esperadas: '.count($identidades));
        $this->newLine();

        try {
            $filas = $this->cargarYValidar($identidades);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Clasificación previa: PENDIENTE, YA (en cuarentena) o CONFLICTO.
        $clases = [];
        $conflictos = [];
        foreach ($filas as $slug => $fila) {
            $clase = $this->clasificar($fila, $identidades[$slug]);
            $clases[$slug] = $clase;
            if ($clase === 'CONFLICTO') {
                $conflictos[] = $slug;
            }
        }

        if ($conflictos !== []) {
            $this->error('CONFLICTO: estas filas no están ni en el estado anterior esperado ni en el objetivo:');
            foreach ($conflictos as $slug) {
                $this->line('  · '.$slug.'  hash='.$this->hashDe($filas[$slug]));
            }
            $this->error('No se modificó nada. Revísalas a mano antes de reintentar.');

            return self::FAILURE;
        }

        $pendientes = array_keys(array_filter($clases, fn (string $c) => $c === 'PENDIENTE'));
        $yaEstaban = array_keys(array_filter($clases, fn (string $c) => $c === 'YA'));

        $this->table(
            ['Slug', 'Estado actual', 'Acción'],
            array_map(fn (string $s) => [
                $s,
                $clases[$s] === 'YA' ? 'ya en cuarentena' : 'público',
                $clases[$s] === 'YA' ? 'sin cambios' : 'poner en cuarentena',
            ], array_keys($clases)),
        );
        $this->newLine();
        $this->info('Pendientes: '.count($pendientes).' · Ya en cuarentena: '.count($yaEstaban));

        if (! $ejecutar) {
            $this->newLine();
            $this->comment('Simulación: sin respaldo, sin escritura, sin Scout, sin auditoría.');
            $this->comment('  php artisan charbook:quarantine-unverified-translations --execute --confirm='.self::CONFIRM_QUARANTINE);

            return self::SUCCESS;
        }

        // El respaldo va ANTES de la transacción: si no se puede escribir, no se
        // toca ninguna fila. Sin respaldo no hay vuelta atrás posible.
        $rutaRespaldo = null;
        if ($pendientes !== []) {
            try {
                $rutaRespaldo = $this->escribirRespaldo($filas, $identidades);
            } catch (\Throwable $e) {
                $this->error('No se pudo crear el respaldo: '.$e->getMessage());
                $this->error('No se modificó ninguna fila.');

                return self::FAILURE;
            }
            $this->info('Respaldo: '.self::BACKUP_DISK.':'.$rutaRespaldo);
        }

        if ($pendientes !== []) {
            // Scout queda DESACTIVADO dentro de la transacción: su observer retiraría
            // los documentos del índice al guardar, y un rollback de PostgreSQL no
            // podría devolverlos. La retirada se hace explícita tras el commit.
            Book::withoutSyncingToSearch(function () use ($pendientes, $identidades, $rutaRespaldo): void {
                DB::transaction(function () use ($pendientes, $identidades, $rutaRespaldo): void {
                    $bloqueadas = Book::withTrashed()
                        ->whereIn('slug', $pendientes)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('slug');

                    if ($bloqueadas->count() !== count($pendientes)) {
                        throw new \RuntimeException('Las filas cambiaron entre la validación y el bloqueo.');
                    }

                    foreach ($pendientes as $slug) {
                        $libro = $bloqueadas->get($slug);
                        $ident = $identidades[$slug];

                        // Guardas repetidas DENTRO del bloqueo: entre la lectura previa
                        // y este punto alguien pudo editar la fila.
                        $this->exigirIdentidad($libro, $ident);
                        if ($this->clasificar($libro, $ident) !== 'PENDIENTE') {
                            throw new \RuntimeException("La fila {$slug} dejó de estar pendiente durante el bloqueo.");
                        }

                        $antes = $this->cincoCampos($libro);
                        $libro->forceFill($this->objetivo($ident))->save();
                        $despues = $this->cincoCampos($libro->refresh());

                        AuditLogger::logSystem(
                            'catalog.quarantine_unverified_translation',
                            'book',
                            $libro->id,
                            $libro->title,
                            'Traducción con traductor no verificado para México; retirada del catálogo público.',
                            $antes + ['state_hash' => $this->hashDeCampos($antes)],
                            $despues + [
                                'state_hash' => $this->hashDeCampos($despues),
                                'backup' => $rutaRespaldo === null ? null : basename($rutaRespaldo),
                            ],
                        );
                    }
                });
            });

            $this->info('PostgreSQL: '.count($pendientes).' fila(s) en cuarentena.');
        } else {
            $this->info('PostgreSQL: nada que escribir, las nueve ya estaban en cuarentena.');
        }

        // Tras el commit se retiran del índice TODAS las nueve, no solo las recién
        // escritas: una ejecución anterior pudo dejar PostgreSQL correcto y Scout a
        // medias, y esta segunda pasada debe poder terminar el trabajo.
        return $this->retirarDeScout(array_keys($filas));
    }

    // ═══════════════════════ Restauración ═══════════════════════

    private function restaurar(string $ruta, bool $ejecutar): int
    {
        $disco = Storage::disk(self::BACKUP_DISK);

        if (! $disco->exists($ruta)) {
            $this->error('El respaldo no existe en el disco privado: '.$ruta);

            return self::FAILURE;
        }

        $respaldo = json_decode((string) $disco->get($ruta), true);

        try {
            $this->validarRespaldo($respaldo);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $porSlug = collect($respaldo['rows'])->keyBy('slug');
        $identidades = $this->identidades();

        if ($porSlug->keys()->sort()->values()->all() !== collect($identidades)->keys()->sort()->values()->all()) {
            $this->error('El respaldo no cubre exactamente los nueve slugs esperados.');

            return self::FAILURE;
        }

        $this->info($ejecutar ? '=== RESTAURACIÓN REAL ===' : '=== SIMULACIÓN DE RESTAURACIÓN ===');
        $this->line('Respaldo: '.$ruta.' (formato v'.$respaldo['format_version'].', base '.$respaldo['database'].')');

        try {
            $filas = $this->cargarYValidar($identidades);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $ejecutar) {
            $this->comment('Simulación: nada se escribe.');
            $this->comment('  … --restore='.$ruta.' --execute --confirm='.self::CONFIRM_RESTORE);

            return self::SUCCESS;
        }

        Book::withoutSyncingToSearch(function () use ($identidades, $porSlug): void {
            DB::transaction(function () use ($identidades, $porSlug): void {
                $bloqueadas = Book::withTrashed()
                    ->whereIn('slug', array_keys($identidades))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('slug');

                foreach ($identidades as $slug => $ident) {
                    $libro = $bloqueadas->get($slug);
                    if (! $libro) {
                        throw new \RuntimeException("Falta la fila {$slug} durante la restauración.");
                    }

                    $this->exigirIdentidad($libro, $ident);

                    $guardado = $porSlug->get($slug);
                    $antes = $this->cincoCampos($libro);

                    $restaurado = [
                        'is_published' => (bool) $guardado['is_published'],
                        'is_hidden' => (bool) $guardado['is_hidden'],
                        'allow_download' => (bool) $guardado['allow_download'],
                        'is_featured' => (bool) $guardado['is_featured'],
                        'copyright_holder' => (string) $guardado['copyright_holder'],
                    ];

                    // Idempotente: si ya coincide, no se escribe ni se mueve updated_at.
                    if ($this->hashDeCampos($antes) === $this->hashDeCampos($restaurado)) {
                        continue;
                    }

                    $libro->forceFill($restaurado)->save();
                    $despues = $this->cincoCampos($libro->refresh());

                    AuditLogger::logSystem(
                        'catalog.restore_quarantined_translation',
                        'book',
                        $libro->id,
                        $libro->title,
                        'Restauración desde respaldo privado de cuarentena.',
                        $antes + ['state_hash' => $this->hashDeCampos($antes)],
                        $despues + ['state_hash' => $this->hashDeCampos($despues)],
                    );
                }
            });
        });

        $this->info('PostgreSQL restaurado desde el respaldo.');

        // El índice se sincroniza según el estado RESTAURADO, no a ciegas.
        $frescos = Book::withTrashed()->whereIn('slug', array_keys($identidades))->get();
        $aIndexar = $frescos->filter(fn (Book $b) => $b->shouldBeSearchable());
        $aRetirar = $frescos->reject(fn (Book $b) => $b->shouldBeSearchable());

        try {
            if ($aIndexar->isNotEmpty()) {
                $aIndexar->searchable();
            }
            if ($aRetirar->isNotEmpty()) {
                $aRetirar->unsearchable();
            }
        } catch (\Throwable $e) {
            $this->error('PostgreSQL quedó restaurado, pero Scout falló: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Scout sincronizado según el estado restaurado.');

        return self::SUCCESS;
    }

    // ═══════════════════════ Identidad y validación ═══════════════════════

    /**
     * Las nueve identidades se derivan del catálogo VIVO de
     * `SeedPublicDomainLibrary`, no de una copia. Si aquel catálogo cambia, este
     * comando cambia con él y no puede quedarse desincronizado en silencio.
     *
     * @return array<string,array<string,mixed>>
     */
    private function identidades(): array
    {
        $fuente = new class extends SeedPublicDomainLibrary
        {
            /** @return list<array<string,mixed>> */
            public function exponerCatalogo(): array
            {
                return $this->catalogo();
            }
        };

        $salida = [];
        foreach ($fuente->exponerCatalogo() as $libro) {
            if (($libro['translated'] ?? false) !== true) {
                continue;
            }

            $slug = Str::slug($libro['title']);
            $id = (int) $libro['gutenberg_id'];
            $base = sprintf(
                'Dominio público · %s (†%d) · fuente: Project Gutenberg #%d',
                $libro['author'],
                $libro['death_year'],
                $id,
            );

            $salida[$slug] = [
                'slug' => $slug,
                'gutenberg_id' => $id,
                'title' => $libro['title'],
                'author' => $libro['author'],
                'featured' => (bool) ($libro['featured'] ?? false),
                'file_path' => "books/dominio-publico/{$slug}.epub",
                'cover_url' => "https://www.gutenberg.org/cache/epub/{$id}/pg{$id}.cover.medium.jpg",
                'copyright_anterior' => $base,
                'copyright_objetivo' => $base.self::SUFIJO_CUARENTENA,
            ];
        }

        return $salida;
    }

    /**
     * Carga las filas y aplica TODAS las guardas de identidad. Cualquier fallo
     * aborta el lote entero: no existe la corrección parcial.
     *
     * @param  array<string,array<string,mixed>>  $identidades
     * @return array<string,Book>
     */
    private function cargarYValidar(array $identidades): array
    {
        $slugs = array_keys($identidades);

        $todas = Book::withTrashed()->whereIn('slug', $slugs)->get();

        $repetidos = $todas->groupBy('slug')->filter(fn ($g) => $g->count() > 1)->keys();
        if ($repetidos->isNotEmpty()) {
            throw new \RuntimeException('Slugs duplicados en la base: '.$repetidos->implode(', '));
        }

        $porSlug = $todas->keyBy('slug');

        $faltan = array_diff($slugs, $porSlug->keys()->all());
        if ($faltan !== []) {
            throw new \RuntimeException('Faltan filas para: '.implode(', ', $faltan));
        }

        if ($porSlug->count() !== count($slugs)) {
            throw new \RuntimeException('Se esperaban '.count($slugs).' filas y hay '.$porSlug->count().'.');
        }

        $borradas = $porSlug->filter(fn (Book $b) => $b->trashed())->keys();
        if ($borradas->isNotEmpty()) {
            throw new \RuntimeException('Filas soft-deleted: '.$borradas->implode(', '));
        }

        foreach ($identidades as $slug => $ident) {
            $this->exigirIdentidad($porSlug->get($slug), $ident);
        }

        return $porSlug->all();
    }

    /** @param  array<string,mixed>  $ident */
    private function exigirIdentidad(Book $libro, array $ident): void
    {
        $comprobaciones = [
            'título' => [$libro->title, $ident['title']],
            'file_path' => [$libro->file_path, $ident['file_path']],
            'cover_url' => [$libro->cover_url, $ident['cover_url']],
        ];

        foreach ($comprobaciones as $campo => [$actual, $esperado]) {
            if ((string) $actual !== (string) $esperado) {
                throw new \RuntimeException(
                    "{$ident['slug']}: {$campo} no coincide. Actual «{$actual}», esperado «{$esperado}»."
                );
            }
        }

        $autor = (string) ($libro->author?->name ?? '');
        if ($autor !== $ident['author']) {
            throw new \RuntimeException(
                "{$ident['slug']}: autor no coincide. Actual «{$autor}», esperado «{$ident['author']}»."
            );
        }

        // El Gutenberg ID vive dentro de la procedencia; si no está, la fila no es
        // la que este comando cree estar tocando.
        if (! str_contains((string) $libro->copyright_holder, 'Project Gutenberg #'.$ident['gutenberg_id'])) {
            throw new \RuntimeException(
                "{$ident['slug']}: la procedencia no referencia Project Gutenberg #{$ident['gutenberg_id']}."
            );
        }
    }

    // ═══════════════════════ Hash y clasificación ═══════════════════════

    /** @return array<string,mixed> */
    private function cincoCampos(Book $libro): array
    {
        return [
            'is_published' => (bool) $libro->is_published,
            'is_hidden' => (bool) $libro->is_hidden,
            'allow_download' => (bool) $libro->allow_download,
            'is_featured' => (bool) $libro->is_featured,
            'copyright_holder' => (string) $libro->copyright_holder,
        ];
    }

    /**
     * Hash determinista SOLO de los cinco campos de cuarentena, en orden fijo.
     * Deliberadamente excluye `updated_at` y los contadores de lectura: cambian
     * solos y harían saltar la guarda sin que nadie haya editado nada.
     *
     * @param  array<string,mixed>  $campos
     */
    private function hashDeCampos(array $campos): string
    {
        $canonico = [];
        foreach (self::CAMPOS as $campo) {
            $canonico[$campo] = $campo === 'copyright_holder'
                ? (string) ($campos[$campo] ?? '')
                : (bool) ($campos[$campo] ?? false);
        }

        return hash('sha256', json_encode($canonico, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function hashDe(Book $libro): string
    {
        return $this->hashDeCampos($this->cincoCampos($libro));
    }

    /** @param  array<string,mixed>  $ident */
    private function anterior(array $ident): array
    {
        return [
            'is_published' => true,
            'is_hidden' => false,
            'allow_download' => true,
            'is_featured' => $ident['featured'],
            'copyright_holder' => $ident['copyright_anterior'],
        ];
    }

    /** @param  array<string,mixed>  $ident */
    private function objetivo(array $ident): array
    {
        return [
            'is_published' => false,
            'is_hidden' => true,
            'allow_download' => false,
            'is_featured' => false,
            'copyright_holder' => $ident['copyright_objetivo'],
        ];
    }

    /**
     * PENDIENTE = exactamente el estado anterior esperado.
     * YA        = exactamente el estado objetivo.
     * CONFLICTO = cualquier otra cosa, incluida una mezcla parcial.
     *
     * @param  array<string,mixed>  $ident
     */
    private function clasificar(Book $libro, array $ident): string
    {
        $hash = $this->hashDe($libro);

        return match ($hash) {
            $this->hashDeCampos($this->anterior($ident)) => 'PENDIENTE',
            $this->hashDeCampos($this->objetivo($ident)) => 'YA',
            default => 'CONFLICTO',
        };
    }

    // ═══════════════════════ Respaldo ═══════════════════════

    /**
     * @param  array<string,Book>  $filas
     * @param  array<string,array<string,mixed>>  $identidades
     */
    private function escribirRespaldo(array $filas, array $identidades): string
    {
        $disco = Storage::disk(self::BACKUP_DISK);

        $nombre = sprintf(
            '%s/%s-%s.json',
            self::BACKUP_DIR,
            Carbon::now('UTC')->format('Ymd-His'),
            Str::random(16),
        );

        if ($disco->exists($nombre)) {
            throw new \RuntimeException('Ya existe un respaldo con ese nombre: '.$nombre);
        }

        $filasRespaldo = [];
        foreach ($identidades as $slug => $ident) {
            $libro = $filas[$slug];
            $cinco = $this->cincoCampos($libro);

            $filasRespaldo[] = [
                'id' => $libro->id,
                'slug' => $libro->slug,
                'title' => $libro->title,
                'author_id' => $libro->author_id,
                'author_name' => $libro->author?->name,
                'gutenberg_id' => $ident['gutenberg_id'],
            ] + $cinco + [
                'state_hash' => $this->hashDeCampos($cinco),
                'created_at' => optional($libro->created_at)->toIso8601String(),
                'updated_at' => optional($libro->updated_at)->toIso8601String(),
                'views_count' => (int) $libro->views_count,
                'total_readings_count' => (int) $libro->total_readings_count,
                'downloads_count' => (int) $libro->downloads_count,
            ];
        }

        $contenido = json_encode([
            'format_version' => self::BACKUP_FORMAT,
            'generated_at_utc' => Carbon::now('UTC')->toIso8601String(),
            'command' => $this->getName(),
            'git_head' => $this->cabezaGit(),
            'database' => $this->baseLogica(),
            'rows' => $filasRespaldo,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($contenido === false || ! $disco->put($nombre, $contenido)) {
            throw new \RuntimeException('El disco privado rechazó la escritura del respaldo.');
        }

        return $nombre;
    }

    /** @param  mixed  $respaldo */
    private function validarRespaldo($respaldo): void
    {
        if (! is_array($respaldo)) {
            throw new \RuntimeException('El respaldo no es un JSON válido.');
        }

        foreach (['format_version', 'database', 'rows'] as $clave) {
            if (! array_key_exists($clave, $respaldo)) {
                throw new \RuntimeException("El respaldo no trae la clave obligatoria «{$clave}».");
            }
        }

        if ((int) $respaldo['format_version'] !== self::BACKUP_FORMAT) {
            throw new \RuntimeException('Versión de respaldo incompatible: '.$respaldo['format_version']);
        }

        if ((string) $respaldo['database'] !== $this->baseLogica()) {
            throw new \RuntimeException(
                'El respaldo pertenece a la base «'.$respaldo['database'].'» y estás conectado a «'.$this->baseLogica().'».'
            );
        }

        if (! is_array($respaldo['rows']) || count($respaldo['rows']) !== 9) {
            throw new \RuntimeException('El respaldo debe contener exactamente nueve filas.');
        }

        foreach ($respaldo['rows'] as $fila) {
            foreach (array_merge(['slug', 'state_hash'], self::CAMPOS) as $clave) {
                if (! array_key_exists($clave, $fila)) {
                    throw new \RuntimeException("Una fila del respaldo no trae «{$clave}».");
                }
            }

            // El hash guardado debe describir los cinco campos guardados: si alguien
            // editó el JSON a mano, aquí se cae.
            if ($this->hashDeCampos($fila) !== $fila['state_hash']) {
                throw new \RuntimeException('El hash de «'.$fila['slug'].'» no corresponde con sus valores: respaldo alterado.');
            }
        }
    }

    // ═══════════════════════ Scout ═══════════════════════

    /**
     * Retira del índice exclusivamente los nueve libros. Nunca `scout:flush` ni un
     * `scout:import` global: eso tocaría documentos ajenos.
     *
     * @param  list<string>  $slugs
     */
    private function retirarDeScout(array $slugs): int
    {
        $libros = Book::withTrashed()->whereIn('slug', $slugs)->get();

        try {
            $libros->unsearchable();
        } catch (\Throwable $e) {
            // PostgreSQL YA está en cuarentena y así se queda: devolver los libros al
            // estado público para "arreglar" el índice sería mucho peor. Se informa y
            // se falla, para que una segunda ejecución reintente solo la limpieza.
            $this->error('PostgreSQL quedó en cuarentena, pero Scout falló: '.$e->getMessage());
            $this->error('Pendiente de retirar del índice: '.implode(', ', $slugs));
            $this->comment('Vuelve a ejecutar el comando: detectará «ya en cuarentena» y reintentará solo Scout.');

            return self::FAILURE;
        }

        $this->info('Scout: '.$libros->count().' libro(s) retirados del índice.');

        return self::SUCCESS;
    }

    // ═══════════════════════ Utilidades ═══════════════════════

    private function baseLogica(): string
    {
        $conexion = config('database.default');

        return (string) config("database.connections.{$conexion}.database");
    }

    /** Metadato forense del respaldo; nunca una guarda. Devuelve null si no se puede leer. */
    private function cabezaGit(): ?string
    {
        try {
            $git = base_path('../../.git');
            $head = @file_get_contents($git.'/HEAD');
            if (! is_string($head)) {
                return null;
            }
            $head = trim($head);

            if (! str_starts_with($head, 'ref: ')) {
                return $head;
            }

            $ref = trim(substr($head, 5));
            $suelta = @file_get_contents($git.'/'.$ref);

            return is_string($suelta) ? trim($suelta) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
