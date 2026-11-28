<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountStatusService;
use App\Services\TwoFactorChallengeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;

class GoogleController extends Controller
{
    public function __construct(
        private readonly AccountStatusService $accountStatus,
        private readonly TwoFactorChallengeService $twoFactorChallenges,
    ) {}

    public function redirect(Request $request)
    {
        $clientState = (string) $request->query('client_state', '');
        abort_unless(
            preg_match('/^[A-Za-z0-9_-]{43,128}$/D', $clientState) === 1,
            400,
            'Invalid OAuth client state.',
        );

        $callbackUrl = $this->googleCallbackUrl($request);
        session([
            'google_oauth_target' => 'web',
            'google_oauth_client_state_hash' => hash('sha256', $clientState),
            'google_oauth_callback' => $callbackUrl,
        ]);

        return Socialite::driver('google')->redirectUrl($callbackUrl)->redirect();
    }

    public function mobileRedirect(Request $request)
    {
        $callbackUrl = $this->googleCallbackUrl($request);

        session([
            'google_oauth_target' => 'mobile',
            'google_oauth_mobile_redirect' => $this->mobileRedirectUri($request),
            'google_oauth_callback' => $callbackUrl,
        ]);

        return Socialite::driver('google')->redirectUrl($callbackUrl)->redirect();
    }

    public function callback(Request $request)
    {
        $callbackUrl = session()->pull('google_oauth_callback');
        $target = session()->pull('google_oauth_target', 'web');
        $mobileRedirect = session()->pull(
            'google_oauth_mobile_redirect',
            config('services.google.mobile_redirect', 'charbookreact://auth/callback'),
        );
        $clientStateHash = session()->pull('google_oauth_client_state_hash');

        if ($target === 'web' && (! is_string($clientStateHash) || strlen($clientStateHash) !== 64)) {
            return $this->oauthFailureRedirect($target, $mobileRedirect);
        }

        try {
            $driver = Socialite::driver('google');
            if ($callbackUrl) {
                $driver->redirectUrl($callbackUrl);
            }

            $googleUser = $driver->user();
        } catch (\Throwable $e) {
            Log::channel('security')->error('Google OAuth callback failed.', ['exception' => $e::class]);

            return $this->oauthFailureRedirect($target, $mobileRedirect);
        }

        $email = filter_var($googleUser->getEmail(), FILTER_VALIDATE_EMAIL);
        $subject = $googleUser->getId();
        if (! is_string($email)
            || ! is_string($subject)
            || $subject === ''
            || ($googleUser->getRaw()['email_verified'] ?? false) !== true) {
            return $this->oauthFailureRedirect($target, $mobileRedirect);
        }

        $user = Cache::lock('google_identity:'.hash('sha256', $subject), 30)
            ->get(fn () => $this->resolveGoogleUser($googleUser, $email, $subject));

        if (! $user instanceof User) {
            return $this->oauthFailureRedirect($target, $mobileRedirect);
        }

        $accountStatus = $this->accountStatus->effectiveStatus($user);
        if ($accountStatus !== User::ACCOUNT_ACTIVE) {
            return $this->oauthAccountBlockedRedirect(
                $accountStatus,
                $target,
                $mobileRedirect,
            );
        }

        if ($target === 'mobile') {
            if ($user->two_factor_enabled) {
                return redirect($this->appendQuery($mobileRedirect, ['error' => 'two_factor_required']));
            }

            $token = $user->createToken(
                'charbook-mobile',
                ['*'],
                now()->addDays(30),
            )->plainTextToken;

            return redirect($this->appendQuery($mobileRedirect, ['token' => $token]))
                ->header('Cache-Control', 'no-store, private')
                ->header('Referrer-Policy', 'no-referrer');
        }

        $exchangeCode = Str::random(64);
        Cache::put(
            $this->exchangeCacheKey($exchangeCode),
            [
                'user_id' => $user->id,
                'client_state_hash' => $clientStateHash,
            ],
            now()->addMinutes(2),
        );

        $frontend = rtrim(config('app.frontend_url', config('app.url')), '/');

        return redirect($frontend.'/auth/callback?'.http_build_query(['code' => $exchangeCode]));
    }

    public function exchange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'alpha_num:ascii', 'size:64'],
            'client_state' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43,128}$/D'],
        ]);

        $cacheKey = $this->exchangeCacheKey($data['code']);
        $stateHash = hash('sha256', $data['client_state']);
        $payload = Cache::lock($cacheKey.':consume', 120)->get(function () use ($cacheKey, $stateHash): ?array {
            $payload = Cache::get($cacheKey);
            if (! is_array($payload)
                || ! isset($payload['user_id'], $payload['client_state_hash'])
                || ! hash_equals((string) $payload['client_state_hash'], $stateHash)) {
                return null;
            }

            return Cache::forget($cacheKey) ? $payload : null;
        });

        if (! is_array($payload)) {
            throw ValidationException::withMessages([
                'code' => ['El inicio con Google expiró o no es válido.'],
            ]);
        }

        $user = User::find($payload['user_id']);
        if (! $user) {
            throw ValidationException::withMessages([
                'code' => ['El inicio con Google expiró o no es válido.'],
            ]);
        }

        if ($blocked = $this->accountStatus->blockedResponse($user)) {
            return $blocked;
        }

        if ($user->two_factor_enabled) {
            return response()->json($this->twoFactorChallenges->create($user));
        }

        $token = $user->createToken(
            'charbook-web',
            ['*'],
            now()->addDays(30),
        )->plainTextToken;

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar,
            ],
            'token' => $token,
        ]);
    }

    private function resolveGoogleUser(GoogleUser $googleUser, string $email, string $subject): ?User
    {
        $linked = User::where('google_id', $subject)->limit(2)->get();
        if ($linked->isNotEmpty()) {
            return $linked->count() === 1 ? $linked->first() : null;
        }

        $email = Str::lower($email);
        $hostedDomain = $googleUser->getRaw()['hd'] ?? null;
        // Para un alta, el correo servirá para recuperar la cuenta. Hace falta
        // que Google sea autoridad del buzón o que CharBook lo verifique.
        if (! str_ends_with($email, '@gmail.com') && (! is_string($hostedDomain) || $hostedDomain === '')) {
            return null;
        }

        return DB::transaction(function () use ($googleUser, $email, $subject): ?User {
            if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
                return null;
            }

            // firstOrCreate respeta la restricción única de correo si otro
            // registro con la misma dirección termina entre la consulta y el alta.
            $user = User::firstOrCreate(['email' => $email], [
                'name' => $googleUser->getName() ?: $email,
                'google_id' => $subject,
                'avatar' => $googleUser->getAvatar(),
                'username' => User::generateUniqueUsername(Str::before($email, '@')),
            ]);

            if (! $user->wasRecentlyCreated) {
                return null;
            }

            $user->forceFill(['email_verified_at' => now()])->save();
            $user->assignRole('reader');

            return $user;
        });
    }

    private function oauthFailureRedirect(string $target, string $mobileRedirect)
    {
        if ($target === 'mobile') {
            return redirect($this->appendQuery($mobileRedirect, ['error' => 'oauth_failed']));
        }

        $frontend = rtrim(config('app.frontend_url', config('app.url')), '/');

        return redirect($frontend.'/login?error=oauth_failed');
    }

    private function oauthAccountBlockedRedirect(
        string $status,
        string $target,
        string $mobileRedirect,
    ) {
        $error = $status === User::ACCOUNT_BANNED ? 'account_banned' : 'account_suspended';

        if ($target === 'mobile') {
            return redirect($this->appendQuery($mobileRedirect, ['error' => $error]));
        }

        $frontend = rtrim(config('app.frontend_url', config('app.url')), '/');

        return redirect("{$frontend}/login?error={$error}");
    }

    private function mobileRedirectUri(Request $request): string
    {
        $configured = config('services.google.mobile_redirect', 'charbookreact://auth/callback');
        $requested = $request->query('redirect_uri');

        if (! is_string($requested) || $requested === '') {
            return $configured;
        }

        $parts = parse_url($requested);
        $scheme = $parts['scheme'] ?? null;
        $path = $parts['path'] ?? '';

        if ($scheme === 'charbookreact'
            && ($parts['host'] ?? null) === 'auth'
            && $path === '/callback'
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['fragment'])) {
            return $requested;
        }

        if (in_array($scheme, ['exp', 'exps'], true)
            && str_ends_with($path, '/--/auth/callback')
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['fragment'])) {
            $requestedHost = $parts['host'] ?? null;
            $apiHost = $request->getHost();

            if ($requestedHost === $apiHost || in_array($requestedHost, ['localhost', '127.0.0.1'], true)) {
                return $requested;
            }
        }

        return $configured;
    }

    private function googleCallbackUrl(Request $request): string
    {
        $configured = trim((string) config('services.google.callback_url', ''));

        if ($configured !== '') {
            $scheme = parse_url($configured, PHP_URL_SCHEME);
            if (! filter_var($configured, FILTER_VALIDATE_URL)
                || (app()->environment('production') && $scheme !== 'https')) {
                abort(503, 'Google OAuth callback is not configured securely.');
            }

            return $configured;
        }

        if (app()->environment('production')) {
            $redirect = trim((string) config('services.google.redirect', ''));
            if (! filter_var($redirect, FILTER_VALIDATE_URL)
                || parse_url($redirect, PHP_URL_SCHEME) !== 'https') {
                abort(503, 'Google OAuth callback is not configured securely.');
            }

            return $redirect;
        }

        return $request->getSchemeAndHttpHost().'/auth/google/callback';
    }

    private function appendQuery(string $url, array $params): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($params);
    }

    private function exchangeCacheKey(string $code): string
    {
        return 'oauth_exchange:'.hash('sha256', $code);
    }
}
