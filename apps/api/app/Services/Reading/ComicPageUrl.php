<?php

namespace App\Services\Reading;

use App\Models\ComicPage;
use App\Models\User;
use Illuminate\Support\Facades\URL;

class ComicPageUrl
{
    public function forViewer(ComicPage $page, ?User $viewer): ?string
    {
        if ($page->image_path) {
            return URL::temporarySignedRoute(
                'comic-pages.file-proxy',
                now()->addMinutes(5),
                ['page' => $page->id, 'viewer' => $viewer?->id ?? 0],
            );
        }

        $legacyUrl = trim((string) $page->image_url);

        return $legacyUrl !== '' && ! $this->isInternalStorageUrl($legacyUrl)
            ? $legacyUrl
            : null;
    }

    private function isInternalStorageUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return true;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if (preg_match('#(?:^|/)storage(?:/|$)#i', $path) === 1) {
            return true;
        }

        if ($host === ''
            || $host === 'r2.dev'
            || str_ends_with($host, '.r2.dev')
            || $host === 'r2.cloudflarestorage.com'
            || str_ends_with($host, '.r2.cloudflarestorage.com')) {
            return true;
        }

        foreach ([config('app.url'), config('filesystems.disks.r2_covers.url')] as $internalUrl) {
            $internalHost = is_string($internalUrl) ? parse_url($internalUrl, PHP_URL_HOST) : null;
            if (is_string($internalHost) && strtolower($internalHost) === $host) {
                return true;
            }
        }

        return false;
    }
}
