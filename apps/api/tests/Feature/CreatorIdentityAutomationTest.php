<?php

namespace Tests\Feature;

use App\Models\AdminAlert;
use App\Models\CreatorIdentityVerification;
use App\Models\CreatorWallet;
use App\Models\Notification;
use App\Models\User;
use App\Services\PayoutService;
use App\Services\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CreatorIdentityAutomationTest extends TestCase
{
    use RefreshDatabase;

    private const SHUFTI_CLIENT = 'shufti_client_test';
    private const SHUFTI_SECRET = 'shufti_secret_test';
    private const DIDIT_SECRET = 'didit_webhook_secret_test';

    private array $shuftiStatus = [];

    private array $diditDecision = [];

    private ?array $diditCreate = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));

        Config::set('scout.driver', null);
        Config::set('app.frontend_url', 'https://charbook.test');
        Config::set('services.identity.order', ['didit', 'shufti']);
        Config::set('services.didit', ['api_key' => null, 'webhook_secret' => null, 'workflow_id' => null, 'monthly_cap' => 30]);
        Config::set('services.shufti', ['client_id' => self::SHUFTI_CLIENT, 'secret_key' => self::SHUFTI_SECRET, 'monthly_cap' => 10]);

        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }

        foreach (['reader', 'admin', 'super_admin', 'creator'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->fakeProviders();
    }

    public function test_a_creator_is_verified_automatically_by_shufti_and_tied_to_the_stripe_account(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);

        $this->getJson('/api/me/creator/identity')
            ->assertOk()
            ->assertJsonPath('status', 'none')
            ->assertJsonPath('available', true)
            ->assertJsonPath('needs_earnings', false)
            ->assertJsonPath('can_submit', true);

        $url = $this->start()->assertCreated()->assertJsonPath('identity.status', 'pending')->json('url');

        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $this->assertSame('shufti', $verification->provider);
        $this->assertSame($verification->provider_reference, $verification->provider_session_id);
        $this->assertSame('https://app.shuftipro.com/verification/process/'.$verification->provider_reference, $url);
        $this->assertSame($creator->stripe_account_id, $verification->stripe_account_id);
        $this->assertNotSame($url, DB::table('creator_identity_verifications')->where('id', $verification->id)->value('session_url'));

        $this->shuftiStatus[$verification->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($verification->provider_reference)->assertOk();

        $verification->refresh();
        $this->assertSame('approved', $verification->status);
        $this->assertSame('Ana María López Pérez', $verification->legal_name);
        $this->assertSame('7890', $verification->document_last4);
        $this->assertSame('MX', $verification->document_country);
        $this->assertSame('id_card', $verification->document_type);
        $this->assertTrue($verification->over_18);
        $this->assertNotNull($verification->document_fingerprint);
        $this->assertNull(DB::table('creator_identity_verifications')->where('id', $verification->id)->value('session_url'));

        $wallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertNotNull($wallet->identity_verified_at);
        $this->assertSame($creator->stripe_account_id, $wallet->identity_stripe_account_id);
        $this->assertSame(1, Notification::where('user_id', $creator->id)->where('type', 'identity_approved')->count());

        app(PayoutService::class)->assertIdentityReady($creator->fresh(), $wallet);

        $this->getJson('/api/me/creator/identity')->assertJsonPath('status', 'approved')->assertJsonPath('can_submit', false);
        $this->start()->assertStatus(422)->assertJsonPath('errors.identity.0', 'Tu identidad ya está verificada.');
    }

    public function test_the_shufti_request_asks_for_a_live_capture_of_the_whole_document(): void
    {
        Sanctum::actingAs($this->eligibleCreator());
        $this->start('id_card')->assertCreated();

        Sanctum::actingAs($this->eligibleCreator());
        $this->start('passport')->assertCreated();

        $requests = $this->sent('https://api.shuftipro.com/');
        $this->assertCount(2, $requests);

        [$card, $passport] = $requests;
        $this->assertSame('Basic '.base64_encode(self::SHUFTI_CLIENT.':'.self::SHUFTI_SECRET), $card->header('Authorization')[0]);
        $body = $card->data();
        $this->assertSame('0', $body['allow_offline']);
        $this->assertSame('0', $body['document']['allow_offline']);
        $this->assertSame('0', $body['face']['allow_offline']);
        $this->assertSame('1', $body['document']['backside_proof_required']);
        $this->assertSame(['id_card', 'driving_license'], $body['document']['supported_types']);
        $this->assertSame('0', $body['document']['verification_instructions']['allow_screenshot']);
        $this->assertSame('0', $body['manual_review']);
        $this->assertSame('ES', $body['language']);
        $this->assertSame('https://charbook.test/studio/monetizacion?verificacion=1', $body['redirect_url']);
        $this->assertArrayNotHasKey('email', $body);
        $this->assertArrayNotHasKey('callback_url', $body);

        $this->assertSame('0', $passport->data()['document']['backside_proof_required']);
        $this->assertSame(['passport'], $passport->data()['document']['supported_types']);
    }

    public function test_didit_is_used_first_and_shufti_takes_over_when_didit_has_no_credit(): void
    {
        $this->configureDidit();
        $this->diditCreate = ['status' => 400, 'body' => ['detail' => 'Insufficient credits. Please top up your balance.']];

        $first = $this->eligibleCreator();
        Sanctum::actingAs($first);
        $this->start()->assertCreated()->assertJsonPath('url', fn (string $url) => str_starts_with($url, 'https://app.shuftipro.com/'));

        $rows = CreatorIdentityVerification::where('user_id', $first->id)->orderBy('id')->get();
        $this->assertSame(['didit', 'shufti'], $rows->pluck('provider')->all());
        $this->assertSame(['expired', 'pending'], $rows->pluck('status')->all());
        $this->assertSame('quota_exhausted', $rows[0]->provider_status);

        Sanctum::actingAs($this->eligibleCreator());
        $this->start()->assertCreated();

        $this->assertCount(1, $this->sent('https://verification.didit.me/v3/session/'));
        $this->assertCount(2, $this->sent('https://api.shuftipro.com/'));

        $this->actingSuperAdmin();
        $providers = collect($this->getJson('/api/admin/identity-verifications')->assertOk()->json('providers'))->keyBy('name');
        $this->assertFalse($providers['didit']['available']);
        $this->assertSame(2, $providers['shufti']['used']);
    }

    public function test_any_failure_of_one_provider_falls_back_to_the_other(): void
    {
        $this->configureDidit();
        $this->diditCreate = ['status' => 500, 'body' => ['detail' => 'Server error']];

        Sanctum::actingAs($this->eligibleCreator());
        $this->start()->assertCreated()->assertJsonPath('url', fn (string $url) => str_starts_with($url, 'https://app.shuftipro.com/'));
        $this->assertSame('create_failed', CreatorIdentityVerification::where('provider', 'didit')->value('provider_status'));
    }

    public function test_when_every_provider_fails_the_creator_is_asked_to_retry_later(): void
    {
        $this->configureDidit();
        Config::set('services.shufti.client_id', null);
        $this->diditCreate = ['status' => 500, 'body' => ['detail' => 'Server error']];

        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertStatus(503)->assertJsonPath('message', 'No pudimos iniciar la verificación. Inténtalo en unos minutos.');

        $this->assertSame(0, AdminAlert::where('code', 'identity.quota_exhausted')->count());
        $this->assertSame(['expired'], CreatorIdentityVerification::where('user_id', $creator->id)->pluck('status')->all());
        $this->getJson('/api/me/creator/identity')->assertJsonPath('status', 'none')->assertJsonPath('available', true);
    }

    public function test_didit_approves_through_polling(): void
    {
        $this->configureDidit();
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);

        $url = $this->start()->assertCreated()->json('url');
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $this->assertSame('didit', $verification->provider);
        $this->assertSame('https://verify.didit.me/session/'.$verification->provider_session_id, $url);
        $this->assertSame($verification->provider_reference, $this->sent('https://verification.didit.me/v3/session/')[0]->data()['vendor_data']);

        $this->diditDecision[$verification->provider_session_id] = $this->diditApproved();
        $this->getJson('/api/me/creator/identity')->assertJsonPath('status', 'pending');

        $this->travel(20)->seconds();
        $this->getJson('/api/me/creator/identity')->assertJsonPath('status', 'approved');

        $verification->refresh();
        $this->assertSame('MEX', $verification->document_country);
        $this->assertSame('Carmen López', $verification->legal_name);
        $this->assertSame('id_card', $verification->document_type);
        $this->assertNotNull(CreatorWallet::firstWhere('user_id', $creator->id)->identity_verified_at);
    }

    public function test_didit_webhooks_must_be_signed_and_recent(): void
    {
        $this->configureDidit();
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $session = $verification->provider_session_id;
        $this->diditDecision[$session] = $this->diditApproved();

        $payload = $this->diditPayload($session);
        $raw = json_encode($payload, JSON_PRETTY_PRINT);

        $this->diditWebhook($raw, ['X-Signature-V2' => hash_hmac('sha256', $raw, self::DIDIT_SECRET)])->assertUnauthorized();
        $this->diditWebhook($raw, ['X-Signature-V2' => $this->diditSignature($payload, 'otro-secreto')])->assertUnauthorized();
        $this->diditWebhook($raw, ['X-Signature-V2' => $this->diditSignature($payload)], time() - 301)->assertUnauthorized();
        $this->diditWebhook(str_replace('Approved', 'Declined', $raw), ['X-Signature-V2' => $this->diditSignature($payload)])->assertUnauthorized();
        $this->assertSame('pending', $verification->fresh()->status);

        $this->diditWebhook($raw, ['X-Signature-V2-Previous' => $this->diditSignature($payload)])->assertOk();
        $this->assertSame('approved', $verification->fresh()->status);

        $other = $this->eligibleCreator();
        Sanctum::actingAs($other);
        $this->start()->assertCreated();
        $second = CreatorIdentityVerification::firstWhere('user_id', $other->id);
        $this->diditDecision[$second->provider_session_id] = ['status' => 'In Review'];
        $rawSecond = json_encode($this->diditPayload($second->provider_session_id, 'In Review'));
        $this->diditWebhook($rawSecond, ['X-Signature' => hash_hmac('sha256', $rawSecond, self::DIDIT_SECRET)])->assertOk();

        $second->refresh();
        $this->assertSame('rejected', $second->status);
        $this->assertStringStartsWith('No pudimos confirmar tu identidad automáticamente.', $second->rejection_reason);
    }

    public function test_minors_expired_ids_and_failed_checks_never_open_payouts(): void
    {
        $cases = [
            'minor' => [
                $this->shuftiAccepted(['verification_data' => ['document' => ['dob' => now()->subYears(17)->toDateString()]]]),
                'Solo pueden cobrar personas mayores de 18 años.',
            ],
            'expired' => [
                $this->shuftiAccepted(['verification_data' => ['document' => ['expiry_date' => now()->subDay()->toDateString()]]]),
                'Tu identificación está vencida. Usa una identificación vigente.',
            ],
            'face' => [
                $this->shuftiAccepted(['verification_result' => ['face' => 0]]),
                'No pudimos validar tu identificación. Usa una identificación oficial vigente y tómale la foto completa, con buena luz y sin reflejos.',
            ],
            'no_birth_date' => [
                $this->shuftiAccepted(['verification_data' => ['document' => ['dob' => '']]]),
                'No pudimos leer tu fecha de nacimiento en la identificación. Inténtalo con otra identificación vigente.',
            ],
        ];

        foreach ($cases as $name => [$status, $message]) {
            $creator = $this->eligibleCreator();
            Sanctum::actingAs($creator);
            $this->start()->assertCreated();
            $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);

            $this->shuftiStatus[$verification->provider_reference] = $status;
            $this->shuftiWebhook($verification->provider_reference)->assertOk();

            $verification->refresh();
            $this->assertSame('rejected', $verification->status, $name);
            $this->assertSame($message, $verification->rejection_reason, $name);
            $this->assertNull(CreatorWallet::firstWhere('user_id', $creator->id)->identity_verified_at, $name);
            $this->assertSame(1, Notification::where('user_id', $creator->id)->where('type', 'identity_rejected')->count(), $name);
            $this->getJson('/api/me/creator/identity')
                ->assertJsonPath('status', 'rejected')
                ->assertJsonPath('rejection_reason', $message);
        }

        $this->assertFalse(CreatorIdentityVerification::where('rejection_reason', 'Solo pueden cobrar personas mayores de 18 años.')->value('over_18'));
    }

    public function test_declines_and_reviews_are_final_without_manual_review(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);

        $this->shuftiStatus[$verification->provider_reference] = ['event' => 'verification.declined', 'declined_reason' => 'Face could not be verified'];
        $this->shuftiWebhook($verification->provider_reference, 'verification.declined')->assertOk();

        $verification->refresh();
        $this->assertSame('rejected', $verification->status);
        $this->assertSame('La selfie no coincide con la foto de tu identificación o no se tomó en vivo. Tómala tú mismo, de frente y con buena luz.', $verification->rejection_reason);

        $this->getJson('/api/me/creator/identity')->assertJsonPath('can_submit', true);
    }

    public function test_one_document_cannot_verify_two_accounts(): void
    {
        $first = $this->eligibleCreator();
        Sanctum::actingAs($first);
        $this->start()->assertCreated();
        $one = CreatorIdentityVerification::firstWhere('user_id', $first->id);
        $this->shuftiStatus[$one->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($one->provider_reference)->assertOk();
        $this->assertSame('approved', $one->fresh()->status);

        $second = $this->eligibleCreator();
        Sanctum::actingAs($second);
        $this->start()->assertCreated();
        $two = CreatorIdentityVerification::firstWhere('user_id', $second->id);
        $this->shuftiStatus[$two->provider_reference] = $this->shuftiAccepted([
            'verification_data' => ['document' => ['document_number' => 'idmex-1234 5678 90']],
        ]);
        $this->shuftiWebhook($two->provider_reference)->assertOk();

        $two->refresh();
        $this->assertSame('rejected', $two->status);
        $this->assertSame('Esta identificación ya está verificada en otra cuenta de CharBook.', $two->rejection_reason);
        $this->assertNull(CreatorWallet::firstWhere('user_id', $second->id)->identity_verified_at);
    }

    public function test_identity_stays_tied_to_the_stripe_account_that_gets_paid(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $first = CreatorIdentityVerification::firstWhere('user_id', $creator->id);

        $creator->forceFill(['stripe_account_id' => 'acct_swapped_'.$creator->id])->save();
        $this->shuftiStatus[$first->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($first->provider_reference)->assertOk();

        $first->refresh();
        $this->assertSame('rejected', $first->status);
        $this->assertSame('Tu cuenta de cobro en Stripe cambió durante la verificación. Vuelve a verificarte.', $first->rejection_reason);

        Sanctum::actingAs($creator->fresh());
        $this->start()->assertCreated();
        $second = CreatorIdentityVerification::where('user_id', $creator->id)->latest('id')->first();
        $this->shuftiStatus[$second->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($second->provider_reference)->assertOk();
        $this->assertSame('approved', $second->fresh()->status);
        $this->assertSame('acct_swapped_'.$creator->id, CreatorWallet::firstWhere('user_id', $creator->id)->identity_stripe_account_id);

        $creator->forceFill(['stripe_account_id' => 'acct_later_'.$creator->id])->save();
        Sanctum::actingAs($creator->fresh());
        $this->getJson('/api/me/creator/identity')
            ->assertJsonPath('status', 'none')
            ->assertJsonPath('account_changed', true);

        $this->travel(25)->hours();
        $this->start()->assertCreated();
        $third = CreatorIdentityVerification::where('user_id', $creator->id)->latest('id')->first();
        $this->shuftiStatus[$third->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($third->provider_reference)->assertOk();
        $this->assertSame('approved', $third->fresh()->status);
    }

    public function test_verification_needs_a_bank_account_earnings_consent_and_a_creator(): void
    {
        $noBank = $this->eligibleCreator();
        $noBank->forceFill(['stripe_account_id' => null])->save();
        Sanctum::actingAs($noBank->fresh());
        $this->getJson('/api/me/creator/identity')->assertJsonPath('needs_bank', true)->assertJsonPath('can_submit', false);
        $this->start()->assertStatus(422)
            ->assertJsonPath('errors.identity.0', 'Primero conecta tu cuenta bancaria con Stripe; después verifica tu identidad.');

        $poor = $this->eligibleCreator(earned: 100);
        Sanctum::actingAs($poor);
        $this->getJson('/api/me/creator/identity')
            ->assertJsonPath('needs_earnings', true)
            ->assertJsonPath('min_gems', 2500)
            ->assertJsonPath('can_submit', false);
        $this->start()->assertStatus(422)
            ->assertJsonPath('errors.identity.0', 'Podrás verificarte cuando juntes 2,500 CharGemas, lo mínimo para retirar.');

        Sanctum::actingAs($this->eligibleCreator());
        $this->postJson('/api/me/creator/identity/session', ['document_type' => 'id_card'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('consent');
        $this->postJson('/api/me/creator/identity/session', ['document_type' => 'ine', 'consent' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('document_type');

        Sanctum::actingAs(User::factory()->create());
        $this->start()->assertForbidden();

        $this->assertSame(0, CreatorIdentityVerification::count());
        $this->assertCount(0, $this->sent('https://api.shuftipro.com/'));
    }

    public function test_attempts_are_limited_per_day_and_per_month(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);

        $decline = function () use ($creator) {
            $verification = CreatorIdentityVerification::where('user_id', $creator->id)->latest('id')->first();
            $this->shuftiStatus[$verification->provider_reference] = ['event' => 'verification.declined', 'declined_reason' => 'Document is blurry'];
            $this->shuftiWebhook($verification->provider_reference, 'verification.declined')->assertOk();
        };

        $this->start()->assertCreated();
        $decline();
        $this->getJson('/api/me/creator/identity')->assertJsonPath('can_submit', true)->assertJsonPath('limit_message', null);
        $this->start()->assertCreated();
        $decline();
        $this->getJson('/api/me/creator/identity')
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('can_submit', false)
            ->assertJsonPath('limit_message', 'Ya intentaste verificarte hoy. Vuelve a intentarlo mañana.');
        $this->start()->assertStatus(422)->assertJsonPath('errors.identity.0', 'Ya intentaste verificarte hoy. Vuelve a intentarlo mañana.');

        $this->travel(25)->hours();
        $this->start()->assertCreated();
        $decline();

        $this->travel(25)->hours();
        $this->start()->assertStatus(422)
            ->assertJsonPath('errors.identity.0', 'Llegaste al límite de intentos de este mes. Podrás intentarlo de nuevo el día 1 del próximo mes.');

        $this->travelTo(CarbonImmutable::parse('2026-04-01 09:00:00', 'UTC'));
        $this->start()->assertCreated();
    }

    public function test_the_free_monthly_quota_is_never_exceeded(): void
    {
        Config::set('services.shufti.monthly_cap', 1);

        $first = $this->eligibleCreator();
        Sanctum::actingAs($first);
        $this->start()->assertCreated();

        Sanctum::actingAs($this->eligibleCreator());
        $this->getJson('/api/me/creator/identity')->assertJsonPath('available', false)->assertJsonPath('can_submit', false);
        $this->start()->assertStatus(422)
            ->assertJsonPath('errors.identity.0', 'Se acabaron las verificaciones gratis de este mes. Podrás verificarte a partir del día 1 del próximo mes.');
        $this->assertSame(1, AdminAlert::where('code', 'identity.quota_exhausted')->count());

        $abandoned = CreatorIdentityVerification::firstWhere('user_id', $first->id);
        $this->shuftiStatus[$abandoned->provider_reference] = ['event' => 'request.timeout'];
        $this->travel(5)->minutes();
        $this->artisan('charbook:sync-identity-verifications')->assertSuccessful();
        $this->assertSame('expired', $abandoned->fresh()->status);

        $this->start()->assertCreated();
        $this->assertCount(2, $this->sent('https://api.shuftipro.com/'));
    }

    public function test_an_open_session_is_resumed_instead_of_creating_another(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);

        $url = $this->start()->assertCreated()->json('url');
        $this->getJson('/api/me/creator/identity')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('can_resume', true)
            ->assertJsonPath('can_submit', true);

        $this->travel(1)->minutes();
        $this->start()->assertCreated()->assertJsonPath('url', $url);

        $this->assertCount(1, $this->sent('https://api.shuftipro.com/'));
        $this->assertSame(1, CreatorIdentityVerification::where('user_id', $creator->id)->count());
    }

    public function test_stale_sessions_expire_and_the_sync_only_checks_what_is_pending(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);

        $this->travel(8)->days();
        $this->artisan('charbook:sync-identity-verifications')->assertSuccessful();

        $verification->refresh();
        $this->assertSame('expired', $verification->status);
        $this->assertSame('stale', $verification->provider_status);
        $this->assertSame(0, Notification::where('user_id', $creator->id)->count());

        $calls = count($this->sent('https://api.shuftipro.com/status'));
        $this->artisan('charbook:sync-identity-verifications')->assertSuccessful();
        $this->assertCount($calls, $this->sent('https://api.shuftipro.com/status'));
    }

    public function test_without_a_configured_provider_nobody_can_start(): void
    {
        Config::set('services.shufti.client_id', null);
        Sanctum::actingAs($this->eligibleCreator());

        $this->getJson('/api/me/creator/identity')
            ->assertJsonPath('available', false)
            ->assertJsonPath('can_submit', false);
        $this->start()->assertStatus(422)
            ->assertJsonPath('errors.identity.0', 'La verificación de identidad todavía no está disponible. Inténtalo más tarde.');
        $this->assertSame(0, AdminAlert::where('code', 'identity.quota_exhausted')->count());
    }

    public function test_unsigned_or_unknown_webhooks_are_rejected(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $this->shuftiStatus[$verification->provider_reference] = $this->shuftiAccepted();

        $this->shuftiWebhook($verification->provider_reference, 'verification.accepted', 'secreto-falso')->assertUnauthorized();
        $this->call('POST', '/api/webhooks/identity/shufti', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"reference":"x"}')
            ->assertUnauthorized();
        $this->assertCount(0, $this->sent('https://api.shuftipro.com/status'));
        $this->assertSame('pending', $verification->fresh()->status);

        $this->postJson('/api/webhooks/identity/didit', ['session_id' => 'abc'])->assertNotFound();
        $this->postJson('/api/webhooks/identity/stripe', ['reference' => 'abc'])->assertNotFound();
    }

    public function test_only_super_admins_see_the_history_and_never_the_secrets(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $this->shuftiStatus[$verification->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($verification->provider_reference)->assertOk();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/identity-verifications')->assertForbidden();

        $this->actingSuperAdmin();
        $response = $this->getJson('/api/admin/identity-verifications?status=approved')
            ->assertOk()
            ->assertJsonPath('data.0.id', $verification->id)
            ->assertJsonPath('data.0.provider', 'shufti')
            ->assertJsonPath('data.0.over_18', true)
            ->assertJsonPath('data.0.document_last4', '7890')
            ->assertJsonPath('data.0.user.id', $creator->id)
            ->assertJsonMissingPath('data.0.session_url')
            ->assertJsonMissingPath('data.0.document_fingerprint')
            ->assertJsonMissingPath('data.0.provider_reference')
            ->assertJsonMissingPath('data.0.stripe_account_id');

        $shufti = collect($response->json('providers'))->firstWhere('name', 'shufti');
        $this->assertSame(['name' => 'shufti', 'label' => 'Shufti', 'configured' => true, 'used' => 1, 'cap' => 10, 'available' => true], $shufti);
        $this->assertStringNotContainsString(self::SHUFTI_SECRET, $response->getContent());

        $this->getJson('/api/admin/identity-verifications?status=pending')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_shufti_must_pass_every_sub_check_including_the_selfie_match(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);

        $this->shuftiStatus[$verification->provider_reference] = $this->shuftiAccepted([
            'verification_result' => ['document' => ['face_on_document_matched' => 0]],
        ]);
        $this->shuftiWebhook($verification->provider_reference)->assertOk();

        $this->assertSame('rejected', $verification->fresh()->status);
        $this->assertNull(CreatorWallet::firstWhere('user_id', $creator->id)->identity_verified_at);
    }

    public function test_an_unreadable_document_number_is_never_approved(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);

        $this->shuftiStatus[$verification->provider_reference] = $this->shuftiAccepted([
            'verification_data' => ['document' => ['document_number' => 'A-1']],
        ]);
        $this->shuftiWebhook($verification->provider_reference)->assertOk();

        $verification->refresh();
        $this->assertSame('rejected', $verification->status);
        $this->assertSame('No pudimos leer el número de tu identificación. Inténtalo de nuevo con la foto completa, con buena luz y sin reflejos.', $verification->rejection_reason);
    }

    public function test_a_new_verification_of_a_verified_account_must_be_the_same_person(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->approveWithShufti($creator);

        $creator->forceFill(['stripe_account_id' => 'acct_new_'.$creator->id])->save();
        Sanctum::actingAs($creator->fresh());
        $this->start()->assertCreated();
        $stranger = CreatorIdentityVerification::where('user_id', $creator->id)->latest('id')->first();
        $this->shuftiStatus[$stranger->provider_reference] = $this->shuftiAccepted([
            'verification_data' => ['document' => ['dob' => now()->subYears(41)->toDateString(), 'document_number' => 'OTHER998877']],
        ]);
        $this->shuftiWebhook($stranger->provider_reference)->assertOk();

        $stranger->refresh();
        $this->assertSame('rejected', $stranger->status);
        $this->assertSame('Esta identificación no es de la misma persona que ya verificó esta cuenta.', $stranger->rejection_reason);

        $this->travel(25)->hours();
        $this->start()->assertCreated();
        $renewed = CreatorIdentityVerification::where('user_id', $creator->id)->latest('id')->first();
        $this->shuftiStatus[$renewed->provider_reference] = $this->shuftiAccepted([
            'verification_data' => ['document' => ['document_number' => 'RENEWED123456']],
        ]);
        $this->shuftiWebhook($renewed->provider_reference)->assertOk();
        $this->assertSame('approved', $renewed->fresh()->status);
    }

    public function test_duplicates_are_still_found_after_the_app_key_rotates(): void
    {
        $first = $this->eligibleCreator();
        Sanctum::actingAs($first);
        $this->approveWithShufti($first);

        Config::set('app.previous_keys', [config('app.key')]);
        Config::set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        $second = $this->eligibleCreator();
        Sanctum::actingAs($second);
        $this->start()->assertCreated();
        $copy = CreatorIdentityVerification::firstWhere('user_id', $second->id);
        $this->shuftiStatus[$copy->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($copy->provider_reference)->assertOk();

        $copy->refresh();
        $this->assertSame('rejected', $copy->status);
        $this->assertSame('Esta identificación ya está verificada en otra cuenta de CharBook.', $copy->rejection_reason);
    }

    public function test_old_manual_review_requests_are_closed_and_never_block_the_creator(): void
    {
        $creator = $this->eligibleCreator();
        CreatorIdentityVerification::forceCreate(['user_id' => $creator->id, 'status' => 'pending', 'document_type' => 'ine']);
        Sanctum::actingAs($creator);

        $this->getJson('/api/me/creator/identity')
            ->assertJsonPath('status', 'expired')
            ->assertJsonPath('can_submit', true);
        $this->assertSame('legacy_manual', CreatorIdentityVerification::firstWhere('user_id', $creator->id)->provider_status);
        $this->start()->assertCreated();
    }

    public function test_sessions_of_a_provider_taken_out_of_rotation_are_still_followed(): void
    {
        $this->configureDidit();
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $this->assertSame('didit', $verification->provider);

        Config::set('services.identity.order', ['shufti']);
        $this->diditDecision[$verification->provider_session_id] = $this->diditApproved();
        $this->travel(5)->minutes();
        $this->artisan('charbook:sync-identity-verifications')->assertSuccessful();

        $this->assertSame('approved', $verification->fresh()->status);
    }

    public function test_a_provider_without_credit_is_tried_again_after_an_hour(): void
    {
        $this->configureDidit();
        $this->diditCreate = ['status' => 400, 'body' => ['detail' => 'Insufficient credits']];
        Sanctum::actingAs($this->eligibleCreator());
        $this->start()->assertCreated()->assertJsonPath('url', fn (string $url) => str_starts_with($url, 'https://app.shuftipro.com/'));

        $this->diditCreate = null;
        $this->travel(61)->minutes();
        Sanctum::actingAs($this->eligibleCreator());
        $this->start()->assertCreated()->assertJsonPath('url', fn (string $url) => str_starts_with($url, 'https://verify.didit.me/'));

        $this->assertCount(2, $this->sent('https://verification.didit.me/v3/session/'));
    }

    public function test_a_stale_didit_payload_is_rejected_even_when_signed(): void
    {
        $this->configureDidit();
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $this->diditDecision[$verification->provider_session_id] = $this->diditApproved();

        $payload = ['timestamp' => time() - 3600] + $this->diditPayload($verification->provider_session_id);
        $raw = json_encode($payload);
        $this->diditWebhook($raw, ['X-Signature' => hash_hmac('sha256', $raw, self::DIDIT_SECRET)])->assertUnauthorized();

        $this->assertSame('pending', $verification->fresh()->status);
    }

    public function test_an_expired_link_is_replaced_instead_of_resumed(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $first = $this->start()->assertCreated()->json('url');
        $old = CreatorIdentityVerification::firstWhere('user_id', $creator->id);

        $this->travel(55)->minutes();
        $this->getJson('/api/me/creator/identity')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('can_resume', false)
            ->assertJsonPath('can_submit', true);

        $second = $this->start()->assertCreated()->json('url');
        $this->assertNotSame($first, $second);
        $this->assertSame('expired', $old->fresh()->status);
        $this->assertSame('replaced', $old->fresh()->provider_status);
    }

    public function test_a_session_whose_provider_keeps_failing_expires_after_a_week(): void
    {
        $creator = $this->eligibleCreator();
        Sanctum::actingAs($creator);
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::firstWhere('user_id', $creator->id);
        $this->shuftiStatus[$verification->provider_reference] = 'error';

        $this->travel(3)->days();
        $this->artisan('charbook:sync-identity-verifications')->assertSuccessful();
        $this->assertSame('pending', $verification->fresh()->status);

        $this->travel(5)->days();
        $this->artisan('charbook:sync-identity-verifications')->assertSuccessful();
        $verification->refresh();
        $this->assertSame('expired', $verification->status);
        $this->assertSame('provider_error', $verification->provider_status);
    }

    private function approveWithShufti(User $creator): CreatorIdentityVerification
    {
        $this->start()->assertCreated();
        $verification = CreatorIdentityVerification::where('user_id', $creator->id)->latest('id')->first();
        $this->shuftiStatus[$verification->provider_reference] = $this->shuftiAccepted();
        $this->shuftiWebhook($verification->provider_reference)->assertOk();
        $this->assertSame('approved', $verification->fresh()->status);

        return $verification->fresh();
    }

    private function fakeProviders(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            $body = $request->data();

            if ($url === 'https://api.shuftipro.com/') {
                return Http::response([
                    'reference' => $body['reference'],
                    'event' => 'request.pending',
                    'verification_url' => 'https://app.shuftipro.com/verification/process/'.$body['reference'],
                ]);
            }

            if ($url === 'https://api.shuftipro.com/status') {
                $status = $this->shuftiStatus[$body['reference']] ?? ['event' => 'request.pending'];
                if ($status === 'error') {
                    return Http::response(['error' => ['message' => 'Server error']], 500);
                }

                return Http::response(['reference' => $body['reference']] + $status);
            }

            if ($url === 'https://verification.didit.me/v3/session/') {
                if ($this->diditCreate !== null) {
                    return Http::response($this->diditCreate['body'], $this->diditCreate['status']);
                }
                $session = 'sess-'.substr(md5((string) $body['vendor_data']), 0, 16);

                return Http::response([
                    'session_id' => $session,
                    'url' => 'https://verify.didit.me/session/'.$session,
                    'status' => 'Not Started',
                    'vendor_data' => $body['vendor_data'],
                ], 201);
            }

            if (preg_match('#^https://verification\.didit\.me/v3/session/([^/]+)/decision/$#', $url, $match)) {
                return Http::response(['session_id' => $match[1], 'environment' => 'live'] + ($this->diditDecision[$match[1]] ?? ['status' => 'Not Started']));
            }

            return Http::response(['message' => 'Petición inesperada'], 500);
        });
    }

    private function sent(string $url): array
    {
        return Http::recorded(fn (HttpRequest $request) => $request->url() === $url)
            ->map(fn (array $pair) => $pair[0])
            ->values()
            ->all();
    }

    private function configureDidit(): void
    {
        Config::set('services.didit', [
            'api_key' => 'didit_key_test',
            'webhook_secret' => self::DIDIT_SECRET,
            'workflow_id' => '11111111-2222-3333-4444-555555555555',
            'monthly_cap' => 30,
        ]);
    }

    private function eligibleCreator(int $earned = 3000): User
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $creator->assignRole('creator');
        $creator->forceFill(['stripe_account_id' => 'acct_identity_'.$creator->id])->save();
        CreatorWallet::create([
            'user_id' => $creator->id,
            'available_coins' => $earned,
            'lifetime_coins' => $earned,
            'payouts_enabled' => true,
        ]);

        return $creator->fresh();
    }

    private function actingSuperAdmin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);
    }

    private function start(string $type = 'id_card')
    {
        return $this->postJson('/api/me/creator/identity/session', ['document_type' => $type, 'consent' => true]);
    }

    private function shuftiAccepted(array $overrides = []): array
    {
        return array_replace_recursive([
            'event' => 'verification.accepted',
            'country' => 'MX',
            'verification_result' => [
                'document' => ['document' => 1, 'dob' => 1, 'expiry_date' => 1, 'document_number' => 1],
                'face' => 1,
            ],
            'verification_data' => [
                'document' => [
                    'name' => ['first_name' => 'Ana', 'middle_name' => 'María', 'last_name' => 'López Pérez'],
                    'dob' => '1995-06-15',
                    'document_number' => 'IDMEX1234567890',
                    'expiry_date' => now()->addYears(5)->toDateString(),
                    'selected_type' => ['id_card'],
                ],
            ],
        ], $overrides);
    }

    private function diditApproved(): array
    {
        return [
            'status' => 'Approved',
            'id_verifications' => [[
                'node_id' => 'feature_ocr_1',
                'status' => 'Approved',
                'document_type' => 'Identity Card',
                'document_number' => 'MEX987654321',
                'date_of_birth' => '2000-01-20',
                'expiration_date' => now()->addYears(4)->toDateString(),
                'issuing_state' => 'MEX',
                'first_name' => 'Carmen',
                'last_name' => 'López',
                'warnings' => [],
            ]],
            'liveness_checks' => [['node_id' => 'feature_liveness_1', 'status' => 'Approved', 'score' => 97.5]],
            'face_matches' => [['node_id' => 'feature_face_match_1', 'status' => 'Approved', 'score' => 91.0]],
        ];
    }

    private function shuftiWebhook(string $reference, string $event = 'verification.accepted', ?string $secret = null)
    {
        $body = json_encode(['reference' => $reference, 'event' => $event]);
        $signature = hash('sha256', $body.hash('sha256', $secret ?? self::SHUFTI_SECRET));

        return $this->call('POST', '/api/webhooks/identity/shufti', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_SIGNATURE' => $signature,
        ], $body);
    }

    private function diditPayload(string $session, string $status = 'Approved'): array
    {
        return [
            'event_id' => 'evt-'.$session,
            'webhook_type' => 'status.updated',
            'timestamp' => time(),
            'session_id' => $session,
            'status' => $status,
            'environment' => 'live',
            'metadata' => ['nota' => 'Peña / añadido', 'peso' => 100.0, 'vacio' => []],
            'decision' => ['score' => 91.25, 'url' => 'https://verify.didit.me/x'],
        ];
    }

    private function diditSignature(array $payload, string $secret = self::DIDIT_SECRET): string
    {
        $normalize = function ($value) use (&$normalize) {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value, SORT_STRING);
                }

                return array_map($normalize, $value);
            }

            return is_float($value) && floor($value) === $value ? (int) $value : $value;
        };

        return hash_hmac('sha256', json_encode($normalize($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $secret);
    }

    private function diditWebhook(string $raw, array $headers, ?int $timestamp = null)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_TIMESTAMP' => (string) ($timestamp ?? time())];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/api/webhooks/identity/didit', [], [], [], $server, $raw);
    }
}
