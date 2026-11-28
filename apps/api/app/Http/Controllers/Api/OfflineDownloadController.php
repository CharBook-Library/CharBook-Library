<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\OfflineDevice;
use App\Services\Downloads\DownloadRejected;
use App\Services\Downloads\OfflineDownloads;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineDownloadController extends Controller
{
    private const DEVICE_ID_PATTERN = 'regex:/^[A-Za-z0-9-]{16,64}$/';

    public function __construct(private readonly OfflineDownloads $offline) {}

    public function store(Request $request, Book $book): JsonResponse
    {
        $data = $request->validate([
            'device' => ['required', 'array'],
            'device.id' => ['required', 'string', self::DEVICE_ID_PATTERN],
            'device.platform' => ['required', 'string', Rule::in(OfflineDevice::PLATFORMS)],
            'device.name' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            return response()->json($this->offline->download($request->user(), $book, $data['device']));
        } catch (DownloadRejected $e) {
            $body = ['message' => $e->getMessage(), 'reason' => $e->reason];
            if ($e->reason === 'device_limit') {
                $body['devices'] = $this->offline->devices($request->user(), $data['device']['id']);
            }

            return response()->json($body, $e->status);
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'Ya estamos preparando una descarga. Inténtalo de nuevo en unos segundos.',
                'reason' => 'busy',
            ], 429);
        }
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device' => ['required', 'array'],
            'device.id' => ['required', 'string', self::DEVICE_ID_PATTERN],
            'items' => ['sometimes', 'array', 'max:200'],
            'items.*.book_id' => ['required', 'integer', 'min:1'],
            'items.*.fingerprint' => ['nullable', 'string', 'max:64'],
            'reads' => ['sometimes', 'array', 'max:1000'],
            'reads.*.book_id' => ['required', 'integer', 'min:1'],
            'reads.*.chapter_id' => ['nullable', 'integer', 'min:1'],
            'reads.*.read_at' => ['required', 'date'],
        ]);

        return response()->json($this->offline->sync(
            $request->user(),
            $data['device']['id'],
            $data['items'] ?? [],
            $data['reads'] ?? [],
        ));
    }

    public function destroy(Request $request, int $bookId): JsonResponse
    {
        $data = $request->validate([
            'device' => ['required', 'string', self::DEVICE_ID_PATTERN],
        ]);

        $this->offline->remove($request->user(), $data['device'], $bookId);

        return response()->json(['message' => 'Descarga eliminada.']);
    }

    public function devices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device' => ['nullable', 'string', self::DEVICE_ID_PATTERN],
        ]);

        return response()->json([
            'data' => $this->offline->devices($request->user(), $data['device'] ?? null),
            'limits' => $this->offline->limits(),
        ]);
    }

    public function destroyDevice(Request $request, int $deviceId): JsonResponse
    {
        if (! $this->offline->removeDevice($request->user(), $deviceId)) {
            return response()->json(['message' => 'Dispositivo no encontrado.'], 404);
        }

        return response()->json(['message' => 'Dispositivo quitado. Sus descargas se borrarán cuando se conecte a internet.']);
    }
}
