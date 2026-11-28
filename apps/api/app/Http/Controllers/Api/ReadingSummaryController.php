<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiSummary;
use App\Models\Book;
use App\Services\Summaries\AiSummaries;
use App\Services\Summaries\SummaryRequestRejected;
use App\Services\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReadingSummaryController extends Controller
{
    public function __construct(
        private readonly AiSummaries $summaries,
        private readonly UnlockService $unlocks,
    ) {}

    public function chapter(Request $request, Book $book, int $number): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(['chapter', 'recap'])],
        ]);

        abort_if(! $book->isPubliclyReadable(), 404);

        if (! AiSummaries::operational()) {
            return $this->unavailable();
        }

        $chapter = $book->chapters()
            ->where('is_published', true)
            ->where('number', $number)
            ->first();

        if (! $chapter) {
            return response()->json(['message' => 'Capítulo no encontrado'], 404);
        }

        if (! $this->unlocks->chapterAccess($request->user(), $book, $chapter)['access']) {
            return response()->json([
                'code' => 'chapter_locked',
                'message' => 'Desbloquea este capítulo para ver su resumen.',
            ], 403);
        }

        return $this->respond(fn () => $this->summaries->forChapter($request->user(), $book, $chapter, $data['scope']));
    }

    public function epub(Request $request, Book $book): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(['chapter', 'recap'])],
            'index' => ['required', 'integer', 'min:0', 'max:5000'],
        ]);

        if (! AiSummaries::operational()) {
            return $this->unavailable();
        }

        return $this->respond(fn () => $this->summaries->forSection($request->user(), $book, (int) $data['index'], $data['scope']));
    }

    private function respond(callable $resolve): JsonResponse
    {
        try {
            $payload = $resolve();
        } catch (SummaryRequestRejected $e) {
            return response()->json(['code' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json($payload, $payload['status'] === AiSummary::STATUS_PENDING ? 202 : 200);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json([
            'code' => 'ai_summaries_unavailable',
            'message' => 'Los resúmenes con IA estarán disponibles muy pronto.',
        ], 503);
    }
}
