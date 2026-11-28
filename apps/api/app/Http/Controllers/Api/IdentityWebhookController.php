<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IdentityVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IdentityWebhookController extends Controller
{
    public function __construct(private readonly IdentityVerificationService $identity) {}

    public function __invoke(Request $request, string $provider): JsonResponse
    {
        $handled = $this->identity->handleWebhook($provider, $request);

        abort_if($handled === null, 404);
        abort_if($handled === false, 401);

        return response()->json(['received' => true]);
    }
}
