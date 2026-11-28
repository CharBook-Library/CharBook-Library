<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

/*
| Tope global de vida de los tokens, en minutos. FAIL-CLOSED: cualquier valor
| mal configurado (vacío, espacios, texto, 0, negativo, decimal, booleano o por
| encima del máximo) cae a 43200 (30 días). NUNCA a 0/null, porque el guard de
| Sanctum interpreta 0 como "sin expiración" y reabriría los tokens perpetuos.
|
| Se resuelve aquí, con un valor ESCALAR (no un closure), para seguir siendo
| compatible con `php artisan config:cache`.
*/
$sanctumExpirationDefault = 43200; // 30 días
$sanctumExpirationRaw = env('SANCTUM_EXPIRATION_MINUTES', $sanctumExpirationDefault);
// Rechaza booleanos y tipos no escalares; recorta solo si es string.
$sanctumExpirationClean = is_bool($sanctumExpirationRaw) || ! is_scalar($sanctumExpirationRaw)
    ? false
    : filter_var(
        is_string($sanctumExpirationRaw) ? trim($sanctumExpirationRaw) : $sanctumExpirationRaw,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => $sanctumExpirationDefault]],
    );
$sanctumExpiration = $sanctumExpirationClean === false
    ? $sanctumExpirationDefault
    : $sanctumExpirationClean;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
        '%s%s',
        'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
        Sanctum::currentApplicationUrlWithPort(),
        // Sanctum::currentRequestHost(),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    |
    | 43200 minutos = 30 días. Es un TOPE MÁXIMO de respaldo: el guard de Sanctum
    | rechaza un token si su `expires_at` explícito ya venció O si han pasado más
    | de estos minutos desde `created_at`. Las expiraciones explícitas más cortas
    | (login 8h, etc.) siguen mandando; esto solo garantiza que una llamada
    | accidental a createToken() SIN expiresAt no cree una credencial perpetua.
    |
    | El valor se normaliza arriba (fail-closed): siempre un entero 1..43200.
    |
    */

    'expiration' => $sanctumExpiration,

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    | See: https://docs.github.com/en/code-security/secret-scanning/about-secret-scanning
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
