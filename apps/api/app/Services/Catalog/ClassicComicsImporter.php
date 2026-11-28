<?php

namespace App\Services\Catalog;

use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use App\Models\Chapter;
use App\Services\MediaStorage;
use App\Models\ComicPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class ClassicComicsImporter
{
    public const DEFAULT_MANIFEST = 'database/data/classic-comics.json';

    private const API = 'https://commons.wikimedia.org/w/api.php';

    private const IMAGE_HOSTS = ['upload.wikimedia.org', 'thumb.wikimedia.org'];

    private const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    private const MAX_IMAGE_DIM = 8000;

    private const MAX_PAGES = 400;

    private const IMAGE_TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    /** @var callable(int): void */
    private $pause;

    public function __construct(?callable $pause = null)
    {
        $this->pause = $pause ?? static fn (int $ms) => usleep($ms * 1000);
    }

    /** @return list<array<string, mixed>> */
    public function manifest(?string $path = null): array
    {
        $file = $path ?? base_path(self::DEFAULT_MANIFEST);
        $entries = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new InvalidArgumentException('El catálogo de cómics no es una lista JSON válida.');
        }

        foreach ($entries as $i => $entry) {
            $ok = is_array($entry)
                && is_string($entry['key'] ?? null) && preg_match('/^commons:[a-z0-9-]+$/', $entry['key'])
                && is_string($entry['title'] ?? null) && trim($entry['title']) !== ''
                && is_array($entry['authors'] ?? null) && is_string($entry['authors'][0]['name'] ?? null)
                && is_array($entry['episodes'] ?? null) && $entry['episodes'] !== [];
            foreach ($entry['episodes'] ?? [] as $episode) {
                $ok = $ok && is_string($episode['title'] ?? null) && is_string($episode['category'] ?? null)
                    && is_string($episode['match'] ?? null) && @preg_match('/'.$episode['match'].'/u', '') !== false;
            }
            if (! $ok) {
                throw new InvalidArgumentException("La entrada {$i} del catálogo de cómics no es válida.");
            }
        }

        return $entries;
    }

    /** @return array{status:string, message:string, book_id:?int} */
    public function import(array $entry): array
    {
        $book = Book::withTrashed()->where('catalog_source', $entry['key'])->first();
        if ($book?->trashed()) {
            return ['status' => 'skipped', 'message' => 'se eliminó a mano; no se vuelve a crear', 'book_id' => $book->id];
        }

        $creating = ! $book;
        $book ??= new Book;
        $book->fill([
            'title' => $entry['title'],
            'subtitle' => $entry['subtitle'] ?? null,
            'description' => $entry['description'] ?? '',
            'author_id' => $this->author($entry['authors'][0])->id,
            'language' => $entry['language'] ?? 'es',
            'publication_year' => $entry['year'] ?? null,
            'access_type' => 'free',
            'is_featured' => (bool) ($entry['featured'] ?? false),
            'copyright_holder' => 'Dominio público',
            'is_original' => false,
            'is_hidden' => false,
        ]);
        $book->forceFill(['catalog_source' => $entry['key'], 'work_format' => 'comic', 'file_type' => 'pdf', 'file_url' => null, 'file_path' => null]);
        $book->is_published = $book->exists && $book->chapters()->exists();
        $book->save();

        $added = 0;
        foreach ($entry['episodes'] as $number => $episode) {
            if ($book->chapters()->where('number', $number + 1)->exists()) {
                continue;
            }
            $added += $this->importEpisode($book, $number + 1, $episode);
        }

        $first = ComicPage::where('book_id', $book->id)->orderBy('chapter_id')->orderBy('position')->first();
        if ($first && $first->image_path) {
            $media = app(MediaStorage::class);
            $sourceDisk = $media->privateDiskFor($first->image_path);
            if (! $sourceDisk) {
                throw new RuntimeException('No se pudo encontrar la primera página para crear la portada.');
            }
            $coverPath = 'covers/classic-comics/'.Str::random(40).'.'.(pathinfo($first->image_path, PATHINFO_EXTENSION) ?: 'jpg');
            $media->put($coverPath, Storage::disk($sourceDisk)->get($first->image_path), cover: true);
            $coverUrl = $media->coverUrl($coverPath);
            if (! $coverUrl) {
                $media->deleteCover($coverPath);
                throw new RuntimeException('No se pudo publicar la portada de la obra.');
            }
            $book->forceFill([
                'cover_path' => $coverPath,
                'cover_url' => $coverUrl,
                'is_published' => true,
            ]);
        }
        $book->save();
        $book->syncCategoriesAndReindex(
            Category::whereIn('slug', $entry['categories'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $pages = ComicPage::where('book_id', $book->id)->count();

        return [
            'status' => $creating ? 'created' : 'updated',
            'message' => "{$pages} páginas".($added ? " ({$added} nuevas)" : ''),
            'book_id' => $book->id,
        ];
    }

    private function importEpisode(Book $book, int $number, array $episode): int
    {
        $images = $this->categoryImages($episode['category'], $episode['match'], isset($episode['width']) ? (int) $episode['width'] : null);
        if ($images === []) {
            throw new RuntimeException("No se encontraron páginas para «{$episode['title']}».");
        }

        $stored = [];
        try {
            foreach ($images as $url) {
                $stored[] = $this->storeImage($url);
                ($this->pause)(1500);
            }

            DB::transaction(function () use ($book, $number, $episode, $stored) {
                $chapter = Chapter::create([
                    'book_id' => $book->id,
                    'number' => $number,
                    'position' => $number,
                    'title' => $episode['title'],
                    'body' => null,
                    'is_published' => true,
                    'coin_price' => 0,
                ]);
                foreach ($stored as $i => $page) {
                    ComicPage::create([
                        'book_id' => $book->id,
                        'chapter_id' => $chapter->id,
                        'image_path' => $page['path'],
                        'position' => $i + 1,
                        'size' => $page['size'],
                        'width' => $page['width'],
                        'height' => $page['height'],
                    ]);
                }
            });
        } catch (\Throwable $e) {
            $media = app(MediaStorage::class);
            foreach ($stored as $page) {
                $media->deletePrivate($page['path']);
            }
            throw $e;
        }

        return count($stored);
    }

    /** @return list<string> */
    private function categoryImages(string $category, string $match, ?int $width): array
    {
        $titles = [];
        $continue = [];
        $requests = 0;
        do {
            $query = [
                'action' => 'query',
                'generator' => 'categorymembers',
                'gcmtitle' => 'Category:'.$category,
                'gcmtype' => 'file',
                'gcmlimit' => 100,
                'prop' => 'imageinfo',
                'iiprop' => 'url|mime',
                'format' => 'json',
            ];
            if ($width) {
                $query['iiurlwidth'] = $width;
            }
            $query = array_merge($query, array_filter($continue, 'is_scalar'));

            $response = $this->client()->get(self::API, $query);
            if (! $response->successful()) {
                throw new RuntimeException('Wikimedia Commons no respondió.');
            }

            foreach ($response->json('query.pages', []) as $page) {
                $title = (string) ($page['title'] ?? '');
                $info = $page['imageinfo'][0] ?? [];
                $url = (string) (($width ? ($info['thumburl'] ?? null) : null) ?? $info['url'] ?? '');
                $url = preg_replace('/\?.*$/', '', $url) ?? $url;
                if ($title !== '' && $url !== '' && preg_match('/'.$match.'/u', $title)) {
                    $titles[$title] = $url;
                }
            }
            $next = $response->json('continue');
            $continue = is_array($next) ? $next : [];
            ($this->pause)(300);
        } while ($continue !== [] && ++$requests < 50 && count($titles) < self::MAX_PAGES);

        uksort($titles, 'strnatcasecmp');

        return array_values(array_slice($titles, 0, self::MAX_PAGES));
    }

    /** @return array{path:string, size:int, width:int, height:int} */
    private function storeImage(string $url): array
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || ! in_array(strtolower((string) ($parts['host'] ?? '')), self::IMAGE_HOSTS, true)) {
            throw new RuntimeException('Origen de imagen no permitido.');
        }

        $bytes = null;
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $response = $this->client()->withOptions(['allow_redirects' => false])->get($url);
            if ($response->status() === 429 || $response->serverError()) {
                $wait = (int) $response->header('Retry-After');
                ($this->pause)(min(60, max($wait, 5 * $attempt)) * 1000);

                continue;
            }
            if (! $response->successful()) {
                throw new RuntimeException("No se pudo descargar una página ({$response->status()}).");
            }
            $bytes = $response->body();
            break;
        }
        if ($bytes === null) {
            throw new RuntimeException('Wikimedia Commons limitó las descargas; inténtalo más tarde.');
        }

        $size = strlen($bytes);
        $info = $size > 0 && $size <= self::MAX_IMAGE_BYTES ? @getimagesizefromstring($bytes) : false;
        if (! $info || ! isset(self::IMAGE_TYPES[$info[2]]) || $info[0] > self::MAX_IMAGE_DIM || $info[1] > self::MAX_IMAGE_DIM) {
            throw new RuntimeException('Una página no es una imagen válida.');
        }

        $path = 'pages/'.Str::random(40).'.'.self::IMAGE_TYPES[$info[2]];
        app(MediaStorage::class)->put($path, $bytes);

        return ['path' => $path, 'size' => $size, 'width' => (int) $info[0], 'height' => (int) $info[1]];
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::connectTimeout(10)->timeout(60)->withUserAgent('CharBookLibrary/1.0 (classic comics import)');
    }

    private function author(array $data): Author
    {
        return Author::firstOrCreate(
            ['slug' => Str::slug($data['name'])],
            ['name' => $data['name'], 'birth_year' => $data['birth_year'] ?? null, 'death_year' => $data['death_year'] ?? null],
        );
    }
}
