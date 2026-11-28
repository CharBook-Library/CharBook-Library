<?php

namespace Tests\Feature;

use App\Models\AdminAlert;
use App\Models\CreatorIdentityVerification;
use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Models\User;
use App\Services\IdentityVerificationService;
use App\Services\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class CreatorConnectStatusTest extends TestCase
{
    use RefreshDatabase;

    private const RECONNECT_MESSAGE = 'No pudimos acceder a tu cuenta de Stripe. Conéctala de nuevo para recibir tus retiros.';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('scout.driver', null);
        Config::set('services.stripe.secret', 'sk_test_connect_status');
        Config::set('services.stripe.webhook_secret', null);
        Config::set('app.frontend_url', 'https://charbook.test');

        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    public function test_a_connected_account_reports_its_status_and_syncs_the_flag(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_live', false);
        $this->stripe([
            'get /v1/accounts/acct_qa_live' => [200, [
                'id' => 'acct_qa_live',
                'object' => 'account',
                'payouts_enabled' => true,
                'details_submitted' => true,
                'requirements' => ['currently_due' => [], 'eventually_due' => [], 'pending_verification' => [], 'disabled_reason' => null],
            ]],
        ]);
        Sanctum::actingAs($creator);

        $this->getJson('/api/me/creator/connect/status')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('payouts_enabled', true)
            ->assertJsonMissingPath('reconnect_required');

        $this->assertTrue((bool) CreatorWallet::firstWhere('user_id', $creator->id)->payouts_enabled);
    }

    public function test_a_deleted_or_revoked_account_asks_the_creator_to_connect_again(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_gone', true);
        $this->stripe([
            'get /v1/accounts/acct_qa_gone' => $this->noAccess('acct_qa_gone'),
        ]);
        Sanctum::actingAs($creator);

        $response = $this->getJson('/api/me/creator/connect/status')
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('payouts_enabled', false)
            ->assertJsonPath('reconnect_required', true)
            ->assertJsonPath('requirements_due', [])
            ->assertJsonPath('message', self::RECONNECT_MESSAGE);

        $body = $response->getContent();
        $this->assertStringNotContainsString('sk_test', $body);
        $this->assertStringNotContainsString('acct_qa_gone', $body);
        $this->assertStringNotContainsString('access', $body);
        $this->assertFalse((bool) CreatorWallet::firstWhere('user_id', $creator->id)->payouts_enabled);
        $this->assertSame('acct_qa_gone', $creator->fresh()->stripe_account_id);
        $this->assertTrue(AdminAlert::where('code', 'stripe.connect_account_unreachable')->exists());
    }

    public function test_a_missing_account_also_asks_the_creator_to_connect_again(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_missing', true);
        $this->stripe([
            'get /v1/accounts/acct_qa_missing' => [404, ['error' => [
                'code' => 'resource_missing',
                'param' => 'account',
                'type' => 'invalid_request_error',
                'message' => "No such account: 'acct_qa_missing'",
            ]]],
        ]);
        Sanctum::actingAs($creator);

        $this->getJson('/api/me/creator/connect/status')
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('reconnect_required', true);

        $this->assertFalse((bool) CreatorWallet::firstWhere('user_id', $creator->id)->payouts_enabled);
    }

    public function test_other_stripe_errors_are_not_treated_as_a_disconnected_account(): void
    {
        foreach ($this->otherErrors() as $name => $route) {
            $creator = $this->creatorWithAccount('acct_qa_live', true);
            $this->stripe(['get /v1/accounts/acct_qa_live' => $route]);
            Sanctum::actingAs($creator);

            $this->getJson('/api/me/creator/connect/status')->assertStatus(500);

            $this->assertTrue((bool) CreatorWallet::firstWhere('user_id', $creator->id)->payouts_enabled, $name);
            $this->assertSame('acct_qa_live', $creator->fresh()->stripe_account_id, $name);
        }

        $this->assertFalse(AdminAlert::where('code', 'stripe.connect_account_unreachable')->exists());
    }

    public function test_connecting_again_opens_a_new_account_that_needs_a_new_identity_check(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_gone', true);
        $stripe = $this->stripe([
            'post /v1/account_links' => $this->noAccess('acct_qa_gone'),
            'post /v1/accounts' => [200, ['id' => 'acct_qa_new', 'object' => 'account']],
        ]);
        $stripe->after('post /v1/accounts', 'post /v1/account_links', $this->link('acct_qa_new'));
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/connect')
            ->assertOk()
            ->assertJsonPath('url', 'https://connect.stripe.com/setup/e/acct_qa_new/abc');

        $this->assertSame(1, $stripe->count('post /v1/accounts'));
        $this->assertSame('MX', $stripe->call('post /v1/accounts')['params']['country']);
        $links = $stripe->calls('post /v1/account_links');
        $this->assertCount(2, $links);
        $this->assertSame('acct_qa_gone', $links[0]['params']['account']);
        $this->assertSame('acct_qa_new', $links[1]['params']['account']);

        $creator = $creator->fresh();
        $wallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertSame('acct_qa_new', $creator->stripe_account_id);
        $this->assertSame('acct_qa_gone', $wallet->identity_stripe_account_id);
        $this->assertFalse(IdentityVerificationService::walletVerifiedFor($creator, $wallet));

        $audit = DB::table('admin_audit_logs')->where('action', 'creator.stripe_reconnect')->where('entity_id', $creator->id)->first();
        $this->assertNotNull($audit);
        $changes = json_decode($audit->changes, true);
        $this->assertSame('acct_qa_gone', $changes['before']['stripe_account_id']);
        $this->assertSame('acct_qa_new', $changes['after']['stripe_account_id']);
        $this->assertTrue(AdminAlert::where('code', 'stripe.connect_account_replaced')->exists());
    }

    public function test_other_stripe_errors_never_replace_the_account(): void
    {
        foreach ($this->otherErrors() as $name => $route) {
            $creator = $this->creatorWithAccount('acct_qa_live', true);
            $stripe = $this->stripe([
                'post /v1/account_links' => $route,
                'post /v1/accounts' => [200, ['id' => 'acct_qa_new', 'object' => 'account']],
            ]);
            Sanctum::actingAs($creator);

            $this->postJson('/api/me/creator/connect')->assertStatus(500);

            $this->assertSame(0, $stripe->count('post /v1/accounts'), $name);
            $this->assertSame('acct_qa_live', $creator->fresh()->stripe_account_id, $name);
        }

        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'creator.stripe_reconnect')->count());
    }

    public function test_connecting_again_waits_while_a_payout_is_in_process(): void
    {
        foreach (['requested', 'processing'] as $status) {
            $creator = $this->creatorWithAccount('acct_qa_gone', true);
            Payout::create([
                'creator_id' => $creator->id,
                'coins_converted' => 5000,
                'amount_usd' => 50,
                'fee_usd' => 0,
                'currency' => 'mxn',
                'status' => $status,
                'trigger' => 'manual',
            ]);
            $stripe = $this->stripe([
                'post /v1/account_links' => $this->noAccess('acct_qa_gone'),
                'post /v1/accounts' => [200, ['id' => 'acct_qa_new', 'object' => 'account']],
            ]);
            Sanctum::actingAs($creator);

            $this->postJson('/api/me/creator/connect')
                ->assertStatus(422)
                ->assertJsonPath('errors.connect.0', 'Tienes un retiro en proceso. Cuando termine podrás conectar tu cuenta de Stripe de nuevo.');

            $this->assertSame(0, $stripe->count('post /v1/accounts'), $status);
            $this->assertSame('acct_qa_gone', $creator->fresh()->stripe_account_id, $status);
        }
    }

    public function test_a_payout_requested_while_the_new_account_is_created_stops_the_swap(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_gone', true);
        $stripe = $this->stripe([
            'post /v1/account_links' => $this->noAccess('acct_qa_gone'),
            'post /v1/accounts' => [200, ['id' => 'acct_qa_new', 'object' => 'account']],
        ]);
        $stripe->during('post /v1/accounts', function () use ($creator) {
            Payout::create([
                'creator_id' => $creator->id,
                'coins_converted' => 5000,
                'amount_usd' => 50,
                'fee_usd' => 0,
                'currency' => 'mxn',
                'status' => 'requested',
                'trigger' => 'manual',
            ]);
        });
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/connect')
            ->assertStatus(422)
            ->assertJsonPath('errors.connect.0', 'Tienes un retiro en proceso. Cuando termine podrás conectar tu cuenta de Stripe de nuevo.');

        $this->assertSame('acct_qa_gone', $creator->fresh()->stripe_account_id);
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'creator.stripe_reconnect')->count());
    }

    public function test_an_abandoned_identity_check_does_not_block_connecting_again(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_gone', false);
        CreatorWallet::where('user_id', $creator->id)->update(['identity_verified_at' => null, 'identity_stripe_account_id' => null]);
        $pending = (new CreatorIdentityVerification)->forceFill([
            'user_id' => $creator->id,
            'status' => CreatorIdentityVerification::STATUS_PENDING,
            'document_type' => 'ine',
            'provider' => 'didit',
            'stripe_account_id' => 'acct_qa_gone',
        ]);
        $pending->save();
        $stripe = $this->stripe([
            'post /v1/account_links' => $this->noAccess('acct_qa_gone'),
            'post /v1/accounts' => [200, ['id' => 'acct_qa_new', 'object' => 'account']],
        ]);
        $stripe->after('post /v1/accounts', 'post /v1/account_links', $this->link('acct_qa_new'));
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/connect')
            ->assertOk()
            ->assertJsonPath('url', 'https://connect.stripe.com/setup/e/acct_qa_new/abc');

        $creator = $creator->fresh();
        $this->assertSame('acct_qa_new', $creator->stripe_account_id);
        $this->assertSame('acct_qa_gone', $pending->fresh()->stripe_account_id);
        $this->assertFalse(IdentityVerificationService::walletVerifiedFor($creator, CreatorWallet::firstWhere('user_id', $creator->id)));
    }

    public function test_many_replacements_in_a_day_pause_reconnecting_and_alert_the_admins(): void
    {
        foreach (range(1, 3) as $i) {
            DB::table('admin_audit_logs')->insert([
                'admin_id' => null,
                'action' => 'creator.stripe_reconnect',
                'entity_type' => 'user',
                'entity_id' => 1000 + $i,
                'created_at' => now()->subHours($i),
            ]);
        }
        $creator = $this->creatorWithAccount('acct_qa_gone', true);
        $stripe = $this->stripe([
            'post /v1/account_links' => $this->noAccess('acct_qa_gone'),
            'post /v1/accounts' => [200, ['id' => 'acct_qa_new', 'object' => 'account']],
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/connect')
            ->assertStatus(422)
            ->assertJsonPath('errors.connect.0', 'No pudimos conectar tu cuenta de Stripe en este momento. Inténtalo más tarde.');

        $this->assertSame(0, $stripe->count('post /v1/accounts'));
        $this->assertSame('acct_qa_gone', $creator->fresh()->stripe_account_id);
        $this->assertSame('critical', AdminAlert::where('code', 'stripe.connect_replacements_paused')->value('severity'));
    }

    public function test_two_reconnects_at_once_keep_the_first_new_account(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_gone', true);
        $stripe = $this->stripe([
            'post /v1/account_links' => $this->noAccess('acct_qa_gone'),
            'post /v1/accounts' => [200, ['id' => 'acct_qa_second', 'object' => 'account']],
        ]);
        $stripe->during('post /v1/accounts', function () use ($creator) {
            User::whereKey($creator->id)->update(['stripe_account_id' => 'acct_qa_first']);
        });
        $stripe->after('post /v1/accounts', 'post /v1/account_links', $this->link('acct_qa_first'));
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/connect')
            ->assertOk()
            ->assertJsonPath('url', 'https://connect.stripe.com/setup/e/acct_qa_first/abc');

        $this->assertSame('acct_qa_first', $creator->fresh()->stripe_account_id);
        $this->assertSame('acct_qa_first', $stripe->calls('post /v1/account_links')[1]['params']['account']);
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'creator.stripe_reconnect')->count());
    }

    public function test_a_working_account_keeps_its_onboarding_link_without_a_new_account(): void
    {
        $creator = $this->creatorWithAccount('acct_qa_live', false);
        $stripe = $this->stripe([
            'post /v1/account_links' => $this->link('acct_qa_live'),
        ]);
        Sanctum::actingAs($creator);

        $this->postJson('/api/me/creator/connect')
            ->assertOk()
            ->assertJsonPath('url', 'https://connect.stripe.com/setup/e/acct_qa_live/abc');

        $this->assertSame(0, $stripe->count('post /v1/accounts'));
        $this->assertSame('acct_qa_live', $creator->fresh()->stripe_account_id);
    }

    private function creatorWithAccount(string $account, bool $payoutsEnabled): User
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $creator->forceFill(['stripe_account_id' => $account])->save();
        CreatorWallet::create([
            'user_id' => $creator->id,
            'payouts_enabled' => $payoutsEnabled,
            'identity_verified_at' => now(),
            'identity_stripe_account_id' => $account,
        ]);

        return $creator->fresh();
    }

    private function noAccess(string $account): array
    {
        return [403, ['error' => [
            'code' => 'account_invalid',
            'type' => 'invalid_request_error',
            'message' => "The provided key 'sk_test_********tatus' does not have access to account '{$account}' (or that account does not exist). Application access may have been revoked.",
        ]]];
    }

    private function link(string $account): array
    {
        return [200, ['object' => 'account_link', 'url' => "https://connect.stripe.com/setup/e/{$account}/abc"]];
    }

    private function otherErrors(): array
    {
        return [
            'auth' => [401, ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided.']]],
            'permission_without_code' => [403, ['error' => ['type' => 'invalid_request_error', 'message' => 'The provided key does not have the required permissions for this endpoint.']]],
            'rate_limit' => [429, ['error' => ['code' => 'rate_limit', 'type' => 'invalid_request_error', 'message' => 'Too many requests.']]],
            'bad_parameter' => [400, ['error' => ['code' => 'parameter_invalid', 'param' => 'return_url', 'type' => 'invalid_request_error', 'message' => 'Invalid URL.']]],
            'server_error' => [500, ['error' => ['type' => 'api_error', 'message' => 'Something went wrong.']]],
        ];
    }

    private function stripe(array $routes): ConnectStatusStripeStub
    {
        $stub = new ConnectStatusStripeStub($routes);
        ApiRequestor::setHttpClient($stub);

        return $stub;
    }
}

final class ConnectStatusStripeStub implements ClientInterface
{
    public array $calls = [];

    private array $switches = [];

    private array $hooks = [];

    public function __construct(private array $routes) {}

    public function after(string $trigger, string $key, array $route): void
    {
        $this->switches[$trigger][] = [$key, $route];
    }

    public function during(string $key, callable $hook): void
    {
        $this->hooks[$key][] = $hook;
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $key = strtolower((string) $method).' '.(string) parse_url((string) $absUrl, PHP_URL_PATH);
        parse_str((string) parse_url((string) $absUrl, PHP_URL_QUERY), $query);
        $this->calls[] = ['key' => $key, 'params' => array_merge($query, (array) $params), 'headers' => (array) $headers];

        $route = $this->routes[$key] ?? [404, ['error' => ['type' => 'invalid_request_error', 'message' => "Llamada inesperada: {$key}"]]];

        foreach ($this->hooks[$key] ?? [] as $hook) {
            $hook();
        }
        foreach ($this->switches[$key] ?? [] as [$next, $nextRoute]) {
            $this->routes[$next] = $nextRoute;
        }

        return [json_encode($route[1], JSON_THROW_ON_ERROR), $route[0], []];
    }

    public function call(string $key): array
    {
        return $this->calls($key)[0] ?? throw new \RuntimeException("No hubo llamada {$key}");
    }

    public function calls(string $key): array
    {
        return array_values(array_filter($this->calls, fn ($call) => $call['key'] === $key));
    }

    public function count(string $key): int
    {
        return count($this->calls($key));
    }
}
