<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Anthology;
use App\Models\Book;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class SitemapController extends Controller
{
    private const LIMIT = 40000;

    public function __invoke(): JsonResponse
    {
        $data = Cache::remember('sitemap.entries', 3600, function (): array {
            return [
                'books' => Book::query()
                    ->publiclyVisible()
                    ->orderByDesc('updated_at')
                    ->limit(self::LIMIT)
                    ->get(['slug', 'updated_at'])
                    ->map(fn ($book) => ['slug' => $book->slug, 'updated_at' => $book->updated_at?->toIso8601String()])
                    ->values()
                    ->all(),
                'anthologies' => Anthology::query()
                    ->where('is_public', true)
                    ->orderByDesc('updated_at')
                    ->limit(5000)
                    ->get(['slug', 'updated_at'])
                    ->map(fn ($anthology) => ['slug' => $anthology->slug, 'updated_at' => $anthology->updated_at?->toIso8601String()])
                    ->values()
                    ->all(),
                'creators' => User::query()
                    ->where('creator_status', 'approved')
                    ->where('is_public_profile', true)
                    ->where('account_status', User::ACCOUNT_ACTIVE)
                    ->whereNotNull('username')
                    ->orderByDesc('updated_at')
                    ->limit(5000)
                    ->get(['username', 'updated_at'])
                    ->map(fn ($user) => ['username' => $user->username, 'updated_at' => $user->updated_at?->toIso8601String()])
                    ->values()
                    ->all(),
            ];
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'public, max-age=900');
    }
}
