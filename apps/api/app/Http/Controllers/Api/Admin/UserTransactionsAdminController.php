<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeCoinPurchase;
use App\Models\StripePaymentReversal;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AuditLogger;
use App\Services\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class UserTransactionsAdminController extends Controller
{
    private const SUBSCRIPTION_CATEGORIES = ['subscription_premium', 'subscription_plus'];

    private const PAID_PURCHASE_STATUSES = [
        StripeCoinPurchase::STATUS_PENDING_CHARGE,
        StripeCoinPurchase::STATUS_CONFIRMED,
    ];

    private const PURCHASE_STATUS_LABELS = [
        StripeCoinPurchase::STATUS_PENDING_PAYMENT => 'Pago iniciado, sin completar',
        StripeCoinPurchase::STATUS_PAYMENT_FAILED => 'Pago rechazado',
        StripeCoinPurchase::STATUS_PENDING_CHARGE => 'Pagado y acreditado',
        StripeCoinPurchase::STATUS_CONFIRMED => 'Pagado y acreditado',
        StripeCoinPurchase::STATUS_FAILED => 'Pago fallido',
    ];

    private const SUBSCRIPTION_STATUS_LABELS = [
        'active' => 'Activa',
        'trialing' => 'En prueba',
        'past_due' => 'Pago atrasado',
        'unpaid' => 'Sin pagar',
        'incomplete' => 'Pago pendiente',
        'incomplete_expired' => 'Pago vencido',
        'canceled' => 'Cancelada',
        'paused' => 'En pausa',
    ];

    private const MOVEMENT_LABELS = [
        'purchase' => 'Compra de CharCoins',
        'unlock' => 'Desbloqueo de capítulos',
        'work_purchase' => 'Compra de obra completa',
        'ad_reward' => 'Anuncio',
        'daily_login' => 'Recompensa diaria',
        'streak' => 'Racha de 7 días',
        'book_complete' => 'Libro terminado',
        'admin_adjust' => 'Regalo o ajuste de un administrador',
        'refund' => 'Reembolso o disputa',
        'reward_rollup' => 'Recompensas antiguas agrupadas',
        'plan_bonus' => 'Regalo mensual de Premium Plus',
    ];

    private const PLACEMENT_LABELS = [
        'catalog' => 'catálogo',
        'profile' => 'perfil',
        'reward_screen' => 'billetera',
        'between_chapters' => 'entre capítulos',
    ];

    private const PLAN_LABELS = ['premium' => 'Premium', 'premium_plus' => 'Premium Plus'];

    public function __invoke(Request $request, User $user, UnlockService $unlocks): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|min:1|max:100000']);

        $wallet = Wallet::firstWhere('user_id', $user->id);
        $plan = $unlocks->activePlan($user);

        $purchases = StripeCoinPurchase::where('user_id', $user->id)->latest('id')->limit(50)->get();
        $invoices = RevenueEvent::where('user_id', $user->id)
            ->whereIn('category', self::SUBSCRIPTION_CATEGORIES)
            ->where('gross_usd', '>', 0)
            ->latest('id')
            ->limit(50)
            ->get();
        $reversals = StripePaymentReversal::where('user_id', $user->id)->latest('id')->limit(50)->get();
        $subscriptions = Subscription::where('user_id', $user->id)->latest('id')->limit(20)->get();
        $movements = CoinTransaction::where('user_id', $user->id)->latest('id')->paginate(25);

        $paidPurchases = StripeCoinPurchase::where('user_id', $user->id)->whereIn('status', self::PAID_PURCHASE_STATUSES);
        $paidInvoices = RevenueEvent::where('user_id', $user->id)
            ->whereIn('category', self::SUBSCRIPTION_CATEGORIES)
            ->where('gross_usd', '>', 0);

        $lookups = $this->movementLookups($movements->getCollection());

        AuditLogger::log(
            $request,
            'user.transactions_view',
            'user',
            $user->id,
            $user->name,
            'Consulta de pagos y movimientos de CharCoins',
        );

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
            ],
            'summary' => [
                'premium_balance' => (int) ($wallet?->premium_balance ?? 0),
                'reward_balance' => (int) ($wallet?->reward_balance ?? 0),
                'plan' => $plan,
                'plan_label' => $plan ? (self::PLAN_LABELS[$plan] ?? $plan) : 'Sin plan',
                'coin_purchases' => [
                    'count' => (clone $paidPurchases)->count(),
                    'usd' => round(((int) (clone $paidPurchases)->sum('original_amount_cents')) / 100, 2),
                    'coins' => (int) (clone $paidPurchases)->sum('total_coins'),
                ],
                'subscription_payments' => [
                    'count' => (clone $paidInvoices)->count(),
                    'usd' => round((float) (clone $paidInvoices)->sum('gross_usd'), 2),
                ],
                'reversals' => StripePaymentReversal::where('user_id', $user->id)->count(),
            ],
            'subscriptions' => $subscriptions->map(fn (Subscription $subscription) => [
                'id' => $subscription->id,
                'plan' => $subscription->plan,
                'plan_label' => self::PLAN_LABELS[$subscription->plan] ?? $subscription->plan,
                'status' => $subscription->status,
                'status_label' => self::SUBSCRIPTION_STATUS_LABELS[$subscription->status] ?? $subscription->status,
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
                'created_at' => $subscription->created_at?->toIso8601String(),
                'reference' => $subscription->stripe_subscription_id,
            ])->values(),
            'payments' => $this->payments($purchases, $invoices),
            'reversals' => $reversals->map(fn (StripePaymentReversal $reversal) => [
                'id' => $reversal->id,
                'kind' => $reversal->kind,
                'kind_label' => $reversal->kind === StripePaymentReversal::KIND_DISPUTE ? 'Disputa (contracargo)' : 'Reembolso',
                'status' => $reversal->status,
                'amount_usd' => round(((int) $reversal->provider_amount_cents) / 100, 2),
                'coins_removed' => (int) $reversal->applied_coins,
                'created_at' => $reversal->created_at?->toIso8601String(),
                'reference' => $reversal->stripe_object_id,
            ])->values(),
            'movements' => [
                'data' => $movements->getCollection()->map(fn (CoinTransaction $tx) => [
                    'id' => $tx->id,
                    'created_at' => $tx->created_at?->toIso8601String(),
                    'type' => $tx->type,
                    'type_label' => self::MOVEMENT_LABELS[$tx->type] ?? $tx->type,
                    'currency' => $tx->currency,
                    'amount' => (int) $tx->amount,
                    'balance_after' => (int) $tx->balance_after,
                    'detail' => $this->movementDetail($tx, $lookups),
                ])->values(),
                'current_page' => $movements->currentPage(),
                'last_page' => $movements->lastPage(),
                'total' => $movements->total(),
            ],
        ]);
    }

    private function payments(Collection $purchases, Collection $invoices): array
    {
        $rows = $purchases->map(fn (StripeCoinPurchase $purchase) => [
            'kind' => 'coin_purchase',
            'id' => 'coins-'.$purchase->id,
            'created_at' => $purchase->created_at?->toIso8601String(),
            'description' => 'CharCoins · '.($purchase->safe_meta['package_name'] ?? 'paquete'),
            'amount_usd' => round(((int) $purchase->original_amount_cents) / 100, 2),
            'coins' => (int) $purchase->total_coins,
            'status' => $purchase->status,
            'status_label' => self::PURCHASE_STATUS_LABELS[$purchase->status] ?? $purchase->status,
            'paid' => in_array($purchase->status, self::PAID_PURCHASE_STATUSES, true),
            'references' => $this->references([
                'Pago' => $purchase->stripe_payment_intent_id,
                'Cobro' => $purchase->stripe_charge_id,
                'Checkout' => $purchase->stripe_checkout_session_id,
            ]),
        ]);

        $rows = $rows->merge($invoices->map(fn (RevenueEvent $invoice) => [
            'kind' => 'subscription_invoice',
            'id' => 'invoice-'.$invoice->id,
            'created_at' => $invoice->created_at?->toIso8601String(),
            'description' => 'Suscripción '.($invoice->category === 'subscription_plus' ? 'Premium Plus' : 'Premium'),
            'amount_usd' => round((float) $invoice->gross_usd, 2),
            'coins' => null,
            'status' => 'paid',
            'status_label' => 'Pagada',
            'paid' => true,
            'references' => $this->references([
                'Factura' => $invoice->stripe_object_id,
                'Suscripción' => $invoice->meta['subscription'] ?? null,
            ]),
        ]));

        return $rows->sortByDesc('created_at')->take(50)->values()->all();
    }

    private function references(array $values): array
    {
        $references = [];
        foreach ($values as $label => $value) {
            if (is_string($value) && $value !== '') {
                $references[] = ['label' => $label, 'value' => $value];
            }
        }

        return $references;
    }

    private function movementLookups(Collection $movements): array
    {
        $bookIds = $movements->map(fn (CoinTransaction $tx) => $tx->meta['book_id'] ?? null)
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $chapterIds = $movements->flatMap(fn (CoinTransaction $tx) => is_array($tx->meta['chapters'] ?? null) ? $tx->meta['chapters'] : [])
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $packageIds = $movements->map(fn (CoinTransaction $tx) => $tx->meta['package_id'] ?? null)
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        return [
            'books' => $bookIds->isEmpty() ? collect() : Book::withTrashed()->whereIn('id', $bookIds)->pluck('title', 'id'),
            'chapters' => $chapterIds->isEmpty() ? collect() : Chapter::withTrashed()->whereIn('id', $chapterIds)->pluck('number', 'id'),
            'packages' => $packageIds->isEmpty() ? collect() : CoinPackage::whereIn('id', $packageIds)->pluck('name', 'id'),
        ];
    }

    private function movementDetail(CoinTransaction $tx, array $lookups): ?string
    {
        $meta = is_array($tx->meta) ? $tx->meta : [];
        $book = isset($meta['book_id']) && is_numeric($meta['book_id']) ? $lookups['books']->get((int) $meta['book_id']) : null;

        return match ($tx->type) {
            'unlock' => $this->unlockDetail($book, $meta, $lookups['chapters']),
            'work_purchase', 'book_complete' => $book,
            'purchase' => isset($meta['package_id']) && is_numeric($meta['package_id']) && $lookups['packages']->has((int) $meta['package_id'])
                ? 'Paquete '.$lookups['packages']->get((int) $meta['package_id'])
                : null,
            'ad_reward' => is_string($meta['placement'] ?? null) && isset(self::PLACEMENT_LABELS[$meta['placement']])
                ? 'Visto en '.self::PLACEMENT_LABELS[$meta['placement']]
                : null,
            'admin_adjust' => isset($meta['reason']) && is_string($meta['reason']) && trim($meta['reason']) !== ''
                ? 'Motivo: '.trim($meta['reason'])
                : null,
            'refund' => ($meta['type'] ?? null) === StripePaymentReversal::KIND_DISPUTE ? 'Disputa del pago' : 'Reembolso del pago',
            default => null,
        };
    }

    private function unlockDetail(?string $book, array $meta, Collection $chapters): ?string
    {
        $numbers = collect(is_array($meta['chapters'] ?? null) ? $meta['chapters'] : [])
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => $chapters->get((int) $id))
            ->filter(fn ($number) => $number !== null)
            ->sort()
            ->values();

        $chapterText = match (true) {
            $numbers->isEmpty() => null,
            $numbers->count() === 1 => 'capítulo '.$numbers->first(),
            default => 'capítulos '.$numbers->implode(', '),
        };

        $parts = array_values(array_filter([$book, $chapterText], fn ($part) => $part !== null && $part !== ''));

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
