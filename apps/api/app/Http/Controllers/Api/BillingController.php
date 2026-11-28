<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CoinPackage;
use App\Models\ManualEntitlement;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Legal\LegalConsentService;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use App\Services\StripeSubscriptionPriceNotConfigured;
use App\Services\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Webhook;

/**
 * Checkout (suscripciones + paquetes de monedas) y webhook de Stripe.
 * El webhook es la ÚNICA fuente de verdad de pagos: el success_url del
 * cliente jamás acredita nada.
 */
class BillingController extends Controller
{
    public function __construct(private readonly StripeService $stripe) {}

    /** POST /billing/checkout { package_id } | { plan: premium|premium_plus } */
    public function checkout(Request $request, LegalConsentService $consents): JsonResponse
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            return response()->json([
                'code' => 'financial_operations_disabled',
                'message' => 'Los pagos y las suscripciones están temporalmente desactivados.',
            ], 503);
        }

        $data = $request->validate([
            'package_id' => 'required_without:plan|integer|exists:coin_packages,id',
            'plan' => 'required_without:package_id|string|in:premium,premium_plus',
            'accept_recurring' => ['exclude_unless:plan,premium,premium_plus', 'accepted'],
            'consent_source' => ['nullable', 'string', 'in:web.subscribe_confirm,mobile.subscribe_confirm'],
        ], [
            'accept_recurring.accepted' => 'Confirma que aceptas el cobro automático mensual de la suscripción.',
        ]);

        $front = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')), '/');
        $success = $front . '/monedas?status=success';
        $cancel = $front . '/monedas?status=cancel';

        if (isset($data['package_id'])) {
            $package = CoinPackage::where('is_active', true)->findOrFail($data['package_id']);
            $url = $this->stripe->checkoutCoinPackage($request->user(), $package, $success, $cancel);

            return response()->json(['url' => $url]);
        }

        $user = $request->user();
        $plan = $data['plan'];

        // UNA sola resolución canónica: la MISMA fila decide el plan vigente Y es la
        // que se actualiza en un upgrade. No se usa Entitlements::plan seguido de una
        // segunda consulta (podían divergir). Gana el mayor rango presente
        // (premium_plus > premium), luego el periodo más lejano, luego el id mayor.
        // Solo cuenta lo canónicamente vigente (scopeCanonicalActive); un
        // subscription_tier stale/manual no aparece aquí → se trata como free.
        $canonical = $this->canonicalSubscription($user);
        $current = $canonical?->plan ?? 'free';

        // Premium Plus YA incluye todo lo de Premium: pagar el plan inferior
        // no aporta nada y solo generaría un cobro duplicado.
        if ($current === 'premium_plus' && $plan === 'premium') {
            return response()->json([
                'message' => 'Ya tienes Premium Plus, que incluye todo lo de Premium. Si quieres cambiar de plan, gestiónalo desde el portal de facturación.',
            ], 422);
        }

        // Mismo plan ya activo: evita pagar dos veces lo mismo.
        if ($current === $plan) {
            return response()->json([
                'message' => 'Ya tienes este plan activo.',
            ], 422);
        }

        $consents->recordRecurringCharge(
            $user,
            $plan,
            (float) PlatformSettings::get($plan === 'premium_plus' ? 'subs.premium_plus_price_usd' : 'subs.premium_price_usd'),
            $data['consent_source'] ?? 'web.subscribe_confirm',
            $request,
        );

        // Premium → Premium Plus: upgrade in-place sobre la MISMA fila canónica que
        // justificó la decisión. Un fallo NO se convierte en un checkout paralelo
        // (evita doble suscripción/cobro).
        if ($current === 'premium' && $plan === 'premium_plus') {
            return $this->upgradeToPremiumPlus($user, $canonical);
        }

        // Compra normal (free → premium|premium_plus): checkout de suscripción.
        $success = $front . '/premium?status=success';
        $cancel = $front . '/premium?status=cancel';

        try {
            $url = $this->stripe->checkoutSubscription($user, $plan, $success, $cancel);
        } catch (StripeSubscriptionPriceNotConfigured) {
            // Sin Price de Stripe no se cobra nada: el webhook no podría activar el plan.
            Log::channel('payments')->warning('[stripe] checkout de suscripción rechazado: falta el price del plan en Monetización.', [
                'plan' => $plan,
                'code' => 'subscription_price_not_configured',
            ]);

            return response()->json([
                'code' => 'subscription_price_not_configured',
                'message' => 'Las suscripciones no están disponibles en este momento. Inténtalo de nuevo más tarde.',
            ], 503);
        }

        return response()->json(['url' => $url]);
    }

    /**
     * ÚNICA Subscription canónica del usuario para el flujo de billing: de ella
     * derivan tanto el plan vigente como la fila a actualizar en un upgrade. Solo
     * filas canónicamente vigentes (scopeCanonicalActive); orden determinista: mayor
     * rango (premium_plus > premium), luego periodo más lejano, luego id mayor. La
     * expresión CASE usa literales fijos (sin datos del cliente) y es compatible con
     * PostgreSQL y SQLite.
     */
    private function canonicalSubscription(User $user): ?Subscription
    {
        return Subscription::where('user_id', $user->id)
            ->canonicalActive()
            ->orderByRaw("CASE WHEN plan = 'premium_plus' THEN 2 WHEN plan = 'premium' THEN 1 ELSE 0 END DESC")
            ->orderByDesc('current_period_end')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Upgrade Premium → Premium Plus sobre la MISMA fila canónica ya resuelta (no se
     * ejecuta una segunda selección). Esa instancia se pasa a StripeService, que la
     * revalida por PK y NO busca ninguna sustituta. Ningún fallo cae a checkout:
     *   - fila canónica Premium SIN stripe_subscription_id → 409 subscription_upgrade_unavailable;
     *   - upgrade devuelve false o Stripe lanza → 502 subscription_upgrade_failed.
     * Nunca se expone el mensaje interno de Stripe; el error se registra sin secretos.
     */
    private function upgradeToPremiumPlus(User $user, Subscription $subscription): JsonResponse
    {
        $stripeId = $subscription->stripe_subscription_id;
        if (! is_string($stripeId) || trim($stripeId) === '') {
            return response()->json([
                'code' => 'subscription_upgrade_unavailable',
                'message' => 'No hay una suscripción Premium vigente que se pueda actualizar a Premium Plus.',
            ], 409);
        }

        try {
            $upgraded = $this->stripe->upgradeSubscriptionPlan($user, $subscription, 'premium_plus');
        } catch (\Throwable $e) {
            Log::channel('payments')->error('[stripe] upgrade a Premium Plus lanzó excepción.', [
                'user_id' => $user->id,
                'subscription_id' => $subscription->id,
                'exception' => $e::class,
            ]);

            return response()->json([
                'code' => 'subscription_upgrade_failed',
                'message' => 'No se pudo actualizar tu plan a Premium Plus. Inténtalo de nuevo más tarde.',
            ], 502);
        }

        if (! $upgraded) {
            return response()->json([
                'code' => 'subscription_upgrade_failed',
                'message' => 'No se pudo actualizar tu plan a Premium Plus. Inténtalo de nuevo más tarde.',
            ], 502);
        }

        return response()->json([
            'upgraded' => true,
            'plan' => 'premium_plus',
            'message' => 'Tu plan se actualizó a Premium Plus.',
        ]);
    }

    /**
     * POST /billing/portal — sesión del Stripe Customer Portal.
     * El usuario gestiona allí su suscripción, métodos de pago y facturas.
     * Redirección segura; configuración 100% por variables de entorno.
     */
    public function portal(Request $request): JsonResponse
    {
        $front = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')), '/');

        try {
            $url = $this->stripe->billingPortalUrl($request->user(), $front . '/monedas');
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('[stripe] portal: ' . $e->getMessage());
            return response()->json([
                'message' => 'No se pudo abrir el portal de facturación. Verifica la configuración del Customer Portal en el dashboard de Stripe.',
            ], 502);
        }

        return response()->json(['url' => $url]);
    }

    /** GET /me/subscription — estado completo (amplía el endpoint legacy). */
    public function subscription(Request $request, UnlockService $unlocks): JsonResponse
    {
        $user = $request->user();
        $subs = Subscription::where('user_id', $user->id)
            ->latest()
            ->get(['plan', 'status', 'current_period_end', 'cancel_at_period_end']);
        $gift = ManualEntitlement::where('user_id', $user->id)
            ->currentlyActive()
            ->orderByRaw("CASE WHEN plan = 'premium_plus' THEN 2 WHEN plan = 'premium' THEN 1 ELSE 0 END DESC")
            ->orderByDesc('ends_at')
            ->first(['plan', 'starts_at', 'ends_at']);

        return response()->json([
            'data' => [
                'tier' => $user->subscription_tier ?? 'free',
                'plan' => $unlocks->activePlan($user) ?? 'free',
                'paid_plan' => $unlocks->paidPlan($user) ?? 'free',
                'gift' => $gift
                    ? [
                        'plan' => $gift->plan,
                        'starts_at' => $gift->starts_at?->toIso8601String(),
                        'ends_at' => $gift->ends_at?->toIso8601String(),
                    ]
                    : null,
                'subscriptions' => $subs,
                'prices' => [
                    'premium_usd' => PlatformSettings::get('subs.premium_price_usd'),
                    'premium_plus_usd' => PlatformSettings::get('subs.premium_plus_price_usd'),
                ],
                'premium_unlock_discount_pct' => PlatformSettings::get('subs.premium_unlock_discount_pct'),
            ],
        ]);
    }

    /**
     * POST /webhooks/stripe — firma verificada, idempotente.
     *
     * Seguridad:
     * - Si hay STRIPE_WEBHOOK_SECRET → SIEMPRE se verifica la firma (cualquier entorno).
     * - Sin secret → solo se procesa en local/testing (dev sin `stripe listen`).
     *   En producción/staging un webhook sin secret se rechaza con 500 y log crítico,
     *   de modo que el secret es de facto obligatorio fuera de desarrollo.
     */
    public function webhook(Request $request): JsonResponse
    {
        $secret = config('services.stripe.webhook_secret');

        if ($secret) {
            try {
                $event = Webhook::constructEvent(
                    $request->getContent(),
                    $request->header('Stripe-Signature', ''),
                    $secret,
                );
            } catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $e) {
                // No registramos el contenido ni la firma: nada de secretos en logs.
                Log::channel('payments')->warning('[stripe] firma de webhook inválida — evento rechazado.');
                return response()->json(['error' => 'invalid signature'], 400);
            }
        } else {
            if (! app()->environment(['local', 'testing'])) {
                Log::channel('payments')->critical('[stripe] STRIPE_WEBHOOK_SECRET ausente en entorno "' . app()->environment() . '". Webhook rechazado por seguridad.');
                return response()->json(['error' => 'webhook signing secret not configured'], 500);
            }
            Log::channel('payments')->warning('[stripe] webhook procesado SIN verificación de firma (solo dev). Configura STRIPE_WEBHOOK_SECRET para producción.');
            $event = \Stripe\Event::constructFrom(json_decode($request->getContent(), true));
        }

        try {
            $this->stripe->handleWebhook($event);
        } catch (\Throwable $e) {
            Log::channel('payments')->error("[stripe] error procesando {$event->type}: {$e->getMessage()}");
            return response()->json(['error' => 'processing failed'], 500); // Stripe reintenta
        }

        return response()->json(['received' => true]);
    }
}
