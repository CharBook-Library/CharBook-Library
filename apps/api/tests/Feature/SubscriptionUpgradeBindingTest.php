<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use App\Services\UnlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * StripeService::upgradeSubscriptionPlan recibe la Subscription EXACTA que
 * BillingController resolvió y opera SOLO sobre esa fila: la re-carga por PRIMARY
 * KEY (fresh()) — nunca busca una sustituta — y valida (usuario, plan=premium,
 * status active, periodo futuro, stripe_subscription_id, destino=premium_plus)
 * antes de llamar a Stripe. Se prueba sin red (fake HttpClient del SDK) y con
 * reloj congelado, incluyendo instancias STALE cuya fila cambió en la base.
 */
class SubscriptionUpgradeBindingTest extends TestCase
{
    use RefreshDatabase;

    private const STRIPE_SUB_BODY = [
        'id' => 'sub_stub',
        'object' => 'subscription',
        'status' => 'active',
        'items' => [
            'object' => 'list',
            'data' => [['id' => 'si_stub', 'object' => 'subscription_item']],
        ],
    ];

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 7, 30, 12, 0, 0, 'UTC');
        Carbon::setTestNow($this->now);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sub(User $user, string $plan, array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'current_period_end' => $this->now->copy()->addMonth(),
        ], $overrides));
    }

    private function fakeStripe(): RecordingStripeHttpClient
    {
        Config::set('services.stripe.secret', 'sk_test_upgrade_binding');
        PlatformSettings::set('subs.premium_plus_price_id', 'price_test_plus');

        $client = new RecordingStripeHttpClient(self::STRIPE_SUB_BODY);
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    /** Pasa la instancia TAL CUAL (posiblemente stale); el servicio hace su propio fresh(). */
    private function upgrade(User $user, Subscription $subscription, string $target = 'premium_plus'): bool
    {
        return app(StripeService::class)->upgradeSubscriptionPlan($user->fresh(), $subscription, $target);
    }

    // ═══════════════ Scope canónico = autorización ═══════════════

    public function test_canonical_active_scope_returns_only_valid_rows(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $valid = $this->sub($user, 'premium');
        $this->sub($user, 'premium', ['current_period_end' => $this->now->copy()->subDay()]);
        $this->sub($user, 'premium', ['current_period_end' => null]);
        $this->sub($user, 'premium_plus', ['status' => 'canceled']);
        $this->sub($user, 'premium', ['status' => 'past_due']);
        $this->sub($user, 'gold');

        $ids = Subscription::where('user_id', $user->id)->canonicalActive()->pluck('id')->all();

        $this->assertSame([$valid->id], $ids);
        $this->assertSame('premium', app(UnlockService::class)->activePlan($user->fresh()));
    }

    // ═══════════════ Usa la fila recibida y no busca sustituta ═══════════════

    public function test_service_upgrades_the_received_row_and_never_re_queries(): void
    {
        $client = $this->fakeStripe();
        $user = User::factory()->create(['subscription_tier' => 'premium']);
        $received = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_received', 'current_period_end' => $this->now->copy()->addDays(10)]);
        $other = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_other', 'current_period_end' => $this->now->copy()->addDays(40)]);

        $this->assertTrue($this->upgrade($user, $received));

        $this->assertNotEmpty($client->urls);
        foreach ($client->urls as $url) {
            $this->assertStringContainsString('sub_received', $url);
            $this->assertStringNotContainsString('sub_other', $url);
        }
        $this->assertSame('premium_plus', $received->fresh()->plan);
        $this->assertSame('premium', $other->fresh()->plan);
    }

    public function test_service_ignores_a_better_row_created_after_resolution(): void
    {
        // Se resuelve $received; DESPUÉS aparece una Premium "mejor". El servicio no
        // cambia de fila: opera solo sobre la recibida (que sigue válida).
        $client = $this->fakeStripe();
        $user = User::factory()->create();
        $received = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_received', 'current_period_end' => $this->now->copy()->addDays(10)]);
        $better = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_better', 'current_period_end' => $this->now->copy()->addDays(90)]);

        $this->assertTrue($this->upgrade($user, $received));

        foreach ($client->urls as $url) {
            $this->assertStringContainsString('sub_received', $url);
            $this->assertStringNotContainsString('sub_better', $url);
        }
        $this->assertSame('premium_plus', $received->fresh()->plan);
        $this->assertSame('premium', $better->fresh()->plan);
    }

    // ═══════════════ Validación defensiva sobre la fila (sin Stripe) ═══════════════

    public function test_service_rejects_non_plus_target(): void
    {
        $client = $this->fakeStripe();
        $user = User::factory()->create();
        $row = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_x']);

        $this->assertFalse($this->upgrade($user, $row, 'premium'));
        $this->assertSame([], $client->urls);
    }

    public function test_service_rejects_row_of_other_user(): void
    {
        $client = $this->fakeStripe();
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $row = $this->sub($owner, 'premium', ['stripe_subscription_id' => 'sub_x']);

        $this->assertFalse($this->upgrade($intruder, $row));
        $this->assertSame([], $client->urls);
        $this->assertSame('premium', $row->fresh()->plan);
    }

    public function test_service_rejects_non_premium_row(): void
    {
        $client = $this->fakeStripe();
        $user = User::factory()->create();
        $row = $this->sub($user, 'premium_plus', ['stripe_subscription_id' => 'sub_x']);

        $this->assertFalse($this->upgrade($user, $row));
        $this->assertSame([], $client->urls);
    }

    public function test_service_rejects_missing_stripe_id(): void
    {
        $client = $this->fakeStripe();
        $user = User::factory()->create();
        $row = $this->sub($user, 'premium', ['stripe_subscription_id' => null]);

        $this->assertFalse($this->upgrade($user, $row));
        $this->assertSame([], $client->urls);
    }

    // ═══════════════ Instancia STALE: la fila cambió en la base ═══════════════

    public function test_service_rejects_stale_instance_when_db_row_canceled(): void
    {
        // La fila se cancela en la base SIN tocar la instancia en memoria (sigue
        // 'active'). El fresh() por PK detecta el estado real → false, sin Stripe.
        $client = $this->fakeStripe();
        $user = User::factory()->create();
        $row = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_x']);
        Subscription::where('id', $row->id)->update(['status' => 'canceled']);
        $this->assertSame('active', $row->status); // instancia stale

        $this->assertFalse($this->upgrade($user, $row));
        $this->assertSame([], $client->urls);
        $this->assertSame('premium', $row->fresh()->plan);
    }

    public function test_service_rejects_stale_instance_when_db_period_expired(): void
    {
        $client = $this->fakeStripe();
        $user = User::factory()->create();
        $row = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_x']);
        Subscription::where('id', $row->id)->update(['current_period_end' => $this->now->copy()->subDay()]);

        $this->assertFalse($this->upgrade($user, $row));
        $this->assertSame([], $client->urls);
    }

    public function test_service_rejects_stale_instance_when_db_row_deleted(): void
    {
        $client = $this->fakeStripe();
        $user = User::factory()->create();
        $row = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_x']);
        Subscription::where('id', $row->id)->delete();

        $this->assertFalse($this->upgrade($user, $row));
        $this->assertSame([], $client->urls);
    }
}

/** Fake HTTP client del SDK de Stripe: graba las URLs y devuelve una subscription canónica. */
final class RecordingStripeHttpClient implements ClientInterface
{
    /** @var list<string> */
    public array $urls = [];

    public function __construct(private readonly array $body) {}

    public function request(
        $method,
        $absUrl,
        $headers,
        $params,
        $hasFile,
        $apiMode = 'v1',
        $maxNetworkRetries = null,
    ): array {
        $this->urls[] = (string) $absUrl;

        return [json_encode($this->body, JSON_THROW_ON_ERROR), 200, []];
    }
}
