<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Prevents vendor webhook routes from becoming unsigned when unconfigured. */
class RequireConfiguredWebhookSecrets
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('resend/webhook') && blank(config('resend.webhook.secret'))) {
            abort(404);
        }

        return $next($request);
    }
}
