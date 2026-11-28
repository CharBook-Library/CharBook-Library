<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Services\AccountStatusService;
use App\Services\BookAccessPolicy;
use App\Services\Reading\BookReadingText;
use App\Services\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookReadingTextController extends Controller
{
    public function __construct(
        private readonly BookAccessPolicy $access,
        private readonly UnlockService $unlocks,
        private readonly AccountStatusService $accountStatus,
        private readonly BookReadingText $texts,
    ) {}

    public function __invoke(Request $request, Book $book): JsonResponse
    {
        $user = $request->user('sanctum');
        $public = $this->access->isTrulyPublicFile($book);

        if (! $public) {
            if (! $user) {
                $this->access->assertViewable(null, $book);
                abort(401, 'Inicia sesión para leer esta obra.');
            }
            if ($blocked = $this->accountStatus->blockedResponse($user)) {
                return $blocked;
            }
            $this->access->assertFileAccess($user, $book);
        }

        abort_unless(BookReadingText::supports($book), 422, 'Esta obra no está en formato EPUB.');

        try {
            $sections = $this->texts->sections($book);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        if (! $public && $book->isPaidWork()) {
            $work = $this->unlocks->workAccess($user, $book);
            if ($work['reason'] === 'subscription') {
                $this->unlocks->recordSubscriptionRead($user, $book, null, (int) $work['price']);
            }
        }

        return response()->json(['data' => ['format' => 'epub', 'sections' => $sections]]);
    }
}
