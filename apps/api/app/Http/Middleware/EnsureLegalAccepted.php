<?php

namespace App\Http\Middleware;

use App\Services\Legal\LegalConsentService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLegalAccepted
{
    public function __construct(private readonly LegalConsentService $consents) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! config('legal.enforce', true)) {
            return $next($request);
        }

        $pending = $this->consents->pendingFor($user);
        if ($pending !== []) {
            return response()->json([
                'message' => 'Antes de continuar, acepta los Términos y Condiciones vigentes y confirma que leíste el Aviso de Privacidad.',
                'code' => 'legal_acceptance_required',
                'pending' => $pending,
            ], 428);
        }

        return $next($request);
    }
}
