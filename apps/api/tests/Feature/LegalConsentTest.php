<?php

namespace Tests\Feature;

use App\Models\ConsentEvidence;
use App\Models\ConsentRecord;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\Legal\ConsentLedger;
use App\Services\Legal\LegalConsentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LegalConsentTest extends TestCase
{
    use RefreshDatabase;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['reader', 'admin', 'super_admin', 'creator'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->fixtures = storage_path('framework/testing/legal-'.uniqid());
        foreach (['terms', 'privacy', 'cookies'] as $type) {
            $this->writeDocument($type, 'v1', "{$type} versión 1");
        }
        config([
            'legal.path' => $this->fixtures,
            'legal.current' => ['terms' => 'v1', 'privacy' => 'v1', 'cookies' => 'v1'],
            'legal.owner.name' => 'Empresa de Prueba',
        ]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixtures);

        parent::tearDown();
    }

    public function test_registration_requires_each_acceptance_separately(): void
    {
        Notification::fake();
        $base = [
            'name' => 'Ana Lectora',
            'email' => 'ana@example.com',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
        ];

        $this->postJson('/api/auth/register', $base + ['acknowledge_privacy' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['accept_terms']);
        $this->postJson('/api/auth/register', $base + ['accept_terms' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['acknowledge_privacy']);

        $this->assertDatabaseMissing('users', ['email' => 'ana@example.com']);
        $this->assertSame(0, ConsentRecord::count());
    }

    public function test_registration_records_terms_privacy_and_age_with_exact_versions(): void
    {
        Notification::fake();

        $this->withHeader('User-Agent', 'Navegador de prueba')
            ->postJson('/api/auth/register', [
                'name' => 'Ana Lectora',
                'email' => 'ana@example.com',
                'password' => 'secreto123',
                'password_confirmation' => 'secreto123',
                'accept_terms' => true,
                'acknowledge_privacy' => true,
                'confirm_age' => true,
                'consent_source' => 'web.register',
            ])->assertCreated();

        $user = User::where('email', 'ana@example.com')->firstOrFail();
        $records = ConsentRecord::where('user_id', $user->id)->orderBy('id')->get();

        $this->assertSame(['age_declaration', 'terms', 'privacy'], $records->pluck('kind')->all());
        $this->assertSame(['acknowledged', 'accepted', 'acknowledged'], $records->pluck('action')->all());

        $terms = LegalDocument::where('type', 'terms')->where('version', 'v1')->firstOrFail();
        $termsRecord = $records->firstWhere('kind', 'terms');
        $this->assertSame('v1', $termsRecord->document_version);
        $this->assertSame($terms->content_sha256, $termsRecord->document_sha256);
        $this->assertSame(hash('sha256', $terms->content), $terms->content_sha256);
        $this->assertStringContainsString('Empresa de Prueba', $terms->content);
        $this->assertSame('web.register', $termsRecord->source);
        $this->assertSame('checkbox', $termsRecord->method);
        $this->assertSame('Navegador de prueba', $termsRecord->evidence->user_agent);
        $this->assertNotNull($termsRecord->evidence->ip_address);

        Sanctum::actingAs($user);
        $this->getJson('/api/user')->assertOk()->assertJsonPath('legal_pending', []);
    }

    public function test_registration_without_an_age_checkbox_records_terms_and_privacy(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/register', [
            'name' => 'Ana Lectora',
            'email' => 'ana@example.com',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
            'accept_terms' => true,
            'acknowledge_privacy' => true,
            'consent_source' => 'web.register',
        ])->assertCreated();

        $user = User::where('email', 'ana@example.com')->firstOrFail();
        $this->assertSame(['terms', 'privacy'], ConsentRecord::where('user_id', $user->id)->orderBy('id')->pluck('kind')->all());

        Sanctum::actingAs($user);
        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('legal_pending', [])
            ->assertJsonPath('legal_first_time', false);
    }

    public function test_older_clients_can_still_send_the_age_confirmation(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/me/legal/accept', [
            'documents' => ['terms', 'privacy', 'age'],
            'accept_terms' => true,
            'acknowledge_privacy' => true,
            'confirm_age' => true,
            'source' => 'mobile.legal_dialog',
        ])->assertOk()->assertJsonPath('data.pending', []);

        $this->assertSame(
            ['age_declaration', 'terms', 'privacy'],
            ConsentRecord::where('user_id', $user->id)->orderBy('id')->pluck('kind')->all(),
        );
    }

    public function test_accounts_without_acceptance_and_new_versions_are_pending(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/user')
            ->assertJsonPath('legal_pending', ['terms', 'privacy'])
            ->assertJsonPath('legal_first_time', true);
        $this->getJson('/api/me/legal')->assertJsonPath('data.first_time', true);

        $this->postJson('/api/me/legal/accept', ['documents' => ['terms', 'privacy'], 'accept_terms' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['acknowledge_privacy']);

        $this->postJson('/api/me/legal/accept', [
            'documents' => ['terms', 'privacy'],
            'accept_terms' => true,
            'acknowledge_privacy' => true,
            'source' => 'web.legal_dialog',
        ])->assertOk()->assertJsonPath('data.pending', []);
        $this->assertSame(0, ConsentRecord::where('user_id', $user->id)->where('kind', 'age_declaration')->count());
        $this->getJson('/api/user')->assertJsonPath('legal_first_time', false);

        $this->writeDocument('terms', 'v2', 'terms versión 2', requiresAcceptance: true);
        $this->writeDocument('privacy', 'v2', 'privacy versión 2', requiresAcceptance: false);
        config(['legal.current.terms' => 'v2', 'legal.current.privacy' => 'v2']);

        $this->getJson('/api/user')
            ->assertJsonPath('legal_pending', ['terms'])
            ->assertJsonPath('legal_first_time', false);
        $this->getJson('/api/me/legal')
            ->assertJsonPath('data.first_time', false)
            ->assertJsonPath('data.documents.terms.accepted_version', 'v1')
            ->assertJsonPath('data.documents.terms.current_version', 'v2');

        $this->postJson('/api/me/legal/accept', ['documents' => ['terms'], 'accept_terms' => true])
            ->assertOk()
            ->assertJsonPath('data.pending', []);

        $this->assertSame(['v1', 'v2'], ConsentRecord::where('user_id', $user->id)->where('kind', 'terms')->orderBy('id')->pluck('document_version')->all());
    }

    public function test_a_user_cannot_record_consent_for_someone_else_or_for_an_old_version(): void
    {
        $victim = User::factory()->create();
        $attacker = User::factory()->create();
        Sanctum::actingAs($attacker);

        $this->postJson('/api/me/legal/accept', [
            'documents' => ['terms'],
            'accept_terms' => true,
            'user_id' => $victim->id,
            'document_version' => 'v0',
            'occurred_at' => '2020-01-01 00:00:00',
        ])->assertOk();

        $this->assertSame(0, ConsentRecord::where('user_id', $victim->id)->count());
        $record = ConsentRecord::where('user_id', $attacker->id)->firstOrFail();
        $this->assertSame('v1', $record->document_version);
        $this->assertTrue($record->occurred_at->greaterThan(now()->subMinute()));

        $this->postJson('/api/me/legal/accept', ['documents' => ['cookies'], 'accept_terms' => true])
            ->assertUnprocessable();
    }

    public function test_staff_has_no_way_to_create_or_change_consent_records(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $user = User::factory()->create();
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/consents', ['user_id' => $user->id, 'kind' => 'terms'])->assertStatus(405);
        $this->postJson("/api/admin/users/{$user->id}/consents", ['kind' => 'terms'])->assertStatus(405);
        $this->assertSame(0, ConsentRecord::count());
    }

    public function test_records_are_append_only_at_model_and_database_level(): void
    {
        $record = $this->acceptAs(User::factory()->create());

        $this->assertThrowsMessage(fn () => $record->update(['action' => 'withdrawn']));
        $this->assertThrowsMessage(fn () => $record->delete());
        $this->assertThrowsMessage(fn () => DB::table('consent_records')->where('id', $record->id)->update(['action' => 'withdrawn']));
        $this->assertThrowsMessage(fn () => DB::table('consent_records')->where('id', $record->id)->delete());
        $this->assertThrowsMessage(fn () => DB::table('legal_documents')->update(['title' => 'Otro']));
        $this->assertThrowsMessage(fn () => DB::table('consent_evidence')->update(['ip_address' => '1.1.1.1']));

        $this->assertSame('accepted', ConsentRecord::findOrFail($record->id)->action);
    }

    public function test_chain_verification_detects_a_forged_or_missing_record(): void
    {
        $user = User::factory()->create();
        $this->acceptAs($user);
        $this->acceptAs($user);

        $ledger = app(ConsentLedger::class);
        $this->assertTrue($ledger->verifyChain()['valid']);

        $last = ConsentRecord::orderByDesc('id')->firstOrFail();
        DB::table('consent_records')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $user->id,
            'kind' => 'terms',
            'action' => 'accepted',
            'document_version' => 'v1',
            'method' => 'checkbox',
            'source' => 'web.register',
            'occurred_at' => now()->subYear()->format('Y-m-d H:i:s.uP'),
            'evidence_sha256' => str_repeat('a', 64),
            'prev_hash' => $last->record_hash,
            'record_hash' => str_repeat('b', 64),
        ]);

        $result = $ledger->verifyChain();
        $this->assertFalse($result['valid']);
        $this->assertSame('record_altered', $result['first_problem']['reason']);
    }

    public function test_an_invalid_utf8_user_agent_does_not_break_registration(): void
    {
        Notification::fake();

        $this->withHeader('User-Agent', "Mozilla/5.0 (caf\xE9)")
            ->postJson('/api/auth/register', [
                'name' => 'Ana Lectora',
                'email' => 'ana@example.com',
                'password' => 'secreto123',
                'password_confirmation' => 'secreto123',
                'accept_terms' => true,
                'acknowledge_privacy' => true,
                'confirm_age' => true,
                'consent_source' => 'web.register',
            ])->assertCreated();

        $this->assertSame(3, ConsentRecord::count());
        $this->assertTrue(app(ConsentLedger::class)->verifyChain()['valid']);
    }

    public function test_evidence_removed_before_its_retention_ends_is_reported(): void
    {
        $this->acceptAs(User::factory()->create());
        $first = ConsentRecord::orderBy('id')->firstOrFail();
        DB::table('consent_evidence')->where('consent_record_id', $first->id)->delete();

        $result = app(ConsentLedger::class)->verifyChain();

        $this->assertFalse($result['valid']);
        $this->assertSame('evidence_missing', $result['first_problem']['reason']);
    }

    public function test_records_signed_with_a_previous_ledger_key_still_verify(): void
    {
        config(['legal.ledger_key' => 'old-ledger-key-for-tests-0123456789']);
        $this->acceptAs(User::factory()->create());

        config(['legal.ledger_key' => 'new-ledger-key-for-tests-0123456789', 'legal.previous_ledger_keys' => []]);
        $this->assertSame('record_altered', app(ConsentLedger::class)->verifyChain()['first_problem']['reason']);

        config(['legal.previous_ledger_keys' => ['old-ledger-key-for-tests-0123456789']]);
        $this->assertTrue(app(ConsentLedger::class)->verifyChain()['valid']);
    }

    public function test_documents_are_not_frozen_without_the_owner_data_when_it_is_required(): void
    {
        config([
            'legal.require_owner_data' => true,
            'legal.owner.name' => null,
            'legal.owner.address' => null,
            'legal.owner.phone' => null,
        ]);

        $this->getJson('/api/legal/terms')->assertStatus(503);
        $this->assertSame(0, LegalDocument::count());
        $this->assertDatabaseHas('admin_alerts', ['code' => 'legal.document_unpublished.terms']);

        config([
            'legal.owner.name' => 'Empresa de Prueba',
            'legal.owner.address' => 'Calle Uno 1, Ciudad de México',
            'legal.owner.phone' => '+52 55 0000 0000',
        ]);
        Cache::flush();
        $this->getJson('/api/legal/terms')->assertOk();
    }

    public function test_optional_owner_blocks_disappear_until_the_data_exists(): void
    {
        config([
            'legal.require_owner_data' => true,
            'legal.owner.name' => null,
            'legal.owner.address' => null,
            'legal.owner.phone' => null,
            'legal.current.terms' => 'v9',
        ]);
        File::put($this->fixtures.DIRECTORY_SEPARATOR.'terms'.DIRECTORY_SEPARATOR.'v9.json', json_encode([
            'title' => 'Términos de prueba',
            'summary' => 'Resumen v9',
            'requires_acceptance' => true,
            'intro' => 'Introducción',
            'sections' => [[
                'id' => 'contacto',
                'title' => 'Contacto',
                'blocks' => [
                    ['type' => 'p', 'text' => 'Escríbenos a {{owner_email}}.'],
                    ['type' => 'p', 'requires' => ['owner_phone'], 'text' => 'Teléfono {{owner_phone}}.'],
                ],
            ]],
        ], JSON_UNESCAPED_UNICODE));

        $content = json_encode($this->getJson('/api/legal/terms')->assertOk()->json('data.content'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Escríbenos a', $content);
        $this->assertStringNotContainsString('Teléfono', $content);
        $this->assertStringNotContainsString('dato pendiente', $content);
    }

    public function test_pruning_evidence_keeps_the_chain_verifiable(): void
    {
        $guestRecord = app(LegalConsentService::class)->recordCookieChoice(
            null,
            '6f9619ff-8b86-d011-b42d-00c04fc964ff',
            true,
            'accept_all_button',
            'web.cookie_banner',
            request(),
        );
        $this->acceptAs(User::factory()->create());

        $this->travel(800)->days();
        $this->artisan('charbook:prune-consent-evidence')->assertSuccessful();

        $this->assertNull(ConsentEvidence::find($guestRecord->id));
        $this->assertSame(2, ConsentRecord::count());
        $result = app(ConsentLedger::class)->verifyChain();
        $this->assertTrue($result['valid']);
        $this->assertSame(1, $result['evidence_pruned']);
    }

    public function test_cookie_choices_are_recorded_for_guests_and_track_changes(): void
    {
        $consentId = '0f8fad5b-d9cb-469f-a165-70867728950e';

        $this->postJson('/api/consents/cookies', ['consent_id' => $consentId, 'analytics' => false, 'method' => 'reject_optional_button'])
            ->assertCreated()
            ->assertJsonPath('data.action', 'rejected');
        $this->postJson('/api/consents/cookies', ['consent_id' => $consentId, 'analytics' => true, 'method' => 'save_preferences_button', 'source' => 'web.cookie_settings'])
            ->assertCreated()
            ->assertJsonPath('data.action', 'updated');
        $this->postJson('/api/consents/cookies', ['consent_id' => $consentId, 'analytics' => false, 'method' => 'save_preferences_button', 'source' => 'web.cookie_settings'])
            ->assertCreated()
            ->assertJsonPath('data.action', 'withdrawn');

        $records = ConsentRecord::where('kind', 'cookies')->orderBy('id')->get();
        $this->assertCount(3, $records);
        $this->assertNull($records[0]->user_id);
        $this->assertSame(['analytics' => false, 'necessary' => true], collect($records[2]->choices)->sortKeys()->all());
        $this->assertNull($records[0]->evidence->ip_address);

        $this->postJson('/api/consents/cookies', ['consent_id' => 'no-es-uuid', 'analytics' => true, 'method' => 'accept_all_button'])
            ->assertUnprocessable();
    }

    public function test_subscription_checkout_requires_and_records_the_recurring_charge_consent(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/billing/checkout', ['plan' => 'premium'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['accept_recurring']);
        $this->assertSame(0, ConsentRecord::where('kind', 'recurring_charge')->count());

        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true, 'consent_source' => 'web.subscribe_confirm']);

        $record = ConsentRecord::where('kind', 'recurring_charge')->firstOrFail();
        $this->assertSame($user->id, (int) $record->user_id);
        $this->assertSame('premium', $record->choices['plan']);
        $this->assertSame(4.99, (float) $record->choices['price_usd']);
        $this->assertSame('web.subscribe_confirm', $record->source);
    }

    public function test_money_actions_wait_for_the_current_terms_when_enforced(): void
    {
        config(['legal.enforce' => true]);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertStatus(428)
            ->assertJsonPath('code', 'legal_acceptance_required');
        $this->assertSame(0, ConsentRecord::where('kind', 'recurring_charge')->count());

        $this->acceptAs($user);
        $this->postJson('/api/me/legal/accept', ['documents' => ['privacy'], 'acknowledge_privacy' => true])->assertOk();

        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertJsonMissing(['code' => 'legal_acceptance_required']);
    }

    public function test_only_super_admins_can_read_the_history_and_every_read_is_audited(): void
    {
        $user = User::factory()->create(['email' => 'lectora@example.com']);
        $this->acceptAs($user);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/consents')->assertForbidden();

        $super = User::factory()->create(['password' => null]);
        $super->assignRole('super_admin');
        Sanctum::actingAs($super);

        $this->getJson('/api/admin/consents?user=lectora@example.com&kind=terms&version=v1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.user.email', 'lectora@example.com')
            ->assertJsonPath('data.0.document.version', 'v1')
            ->assertJsonPath('data.0.kind_label', 'Términos y Condiciones');

        $recordId = ConsentRecord::firstOrFail()->id;
        $this->getJson("/api/admin/consents/{$recordId}")
            ->assertOk()
            ->assertJsonPath('data.verification.valid', true);
        $this->getJson("/api/admin/users/{$user->id}/consents")->assertOk()->assertJsonCount(1, 'records');
        $this->getJson('/api/admin/consents/verify')->assertOk()->assertJsonPath('data.valid', true);

        foreach (['consent.history_view', 'consent.record_view', 'consent.user_view', 'consent.verify'] as $action) {
            $this->assertDatabaseHas('admin_audit_logs', ['action' => $action, 'admin_id' => $super->id]);
        }

        $this->deleteJson('/api/admin/audit-logs/all', ['confirm' => 'ELIMINAR_AUDITORIA', 'reason' => 'Prueba de borrado total del registro'])
            ->assertOk();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'consent.history_view']);
    }

    public function test_history_survives_account_deletion_and_can_be_found_by_email(): void
    {
        $user = User::factory()->create(['email' => 'borrada@example.com', 'password' => null]);
        $this->acceptAs($user);
        $userId = $user->id;
        Sanctum::actingAs($user);
        $this->deleteJson('/api/me/account', ['confirm' => 'ELIMINAR'])->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $userId]);

        $super = User::factory()->create();
        $super->assignRole('super_admin');
        Sanctum::actingAs($super);

        $this->getJson("/api/admin/users/{$userId}/consents")
            ->assertOk()
            ->assertJsonPath('user.exists', false)
            ->assertJsonCount(1, 'records');
        $this->getJson('/api/admin/consents?user=borrada@example.com')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertTrue(app(ConsentLedger::class)->verifyChain()['valid']);
    }

    public function test_public_documents_expose_versions_and_exact_text(): void
    {
        $this->getJson('/api/legal/terms')
            ->assertOk()
            ->assertJsonPath('data.version', 'v1')
            ->assertJsonPath('data.content.title', 'Términos de prueba')
            ->assertJsonPath('data.is_current', true);

        $this->writeDocument('terms', 'v2', 'terms versión 2', requiresAcceptance: true);
        config(['legal.current.terms' => 'v2']);

        $this->getJson('/api/legal/terms')->assertJsonPath('data.version', 'v2');
        $this->getJson('/api/legal/terms/versions')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/legal/terms/versions/v1')
            ->assertOk()
            ->assertJsonPath('data.is_current', false)
            ->assertJsonPath('data.content.sections.0.blocks.0.text', 'terms versión 1');
        $this->getJson('/api/legal/terms/versions/v9')->assertNotFound();
        $this->getJson('/api/legal/otros')->assertNotFound();
    }

    public function test_a_changed_source_file_never_rewrites_the_published_text(): void
    {
        $original = $this->getJson('/api/legal/terms')->json('data.sha256');

        $this->writeDocument('terms', 'v1', 'texto cambiado sin nueva versión');
        Cache::flush();

        $this->assertSame($original, $this->getJson('/api/legal/terms')->json('data.sha256'));
        $this->assertSame(1, LegalDocument::where('type', 'terms')->count());
    }

    private function acceptAs(User $user): ConsentRecord
    {
        return app(LegalConsentService::class)->acceptForUser($user, ['terms'], request(), 'web.legal_dialog')[0];
    }

    private function writeDocument(string $type, string $version, string $text, bool $requiresAcceptance = true): void
    {
        File::ensureDirectoryExists($this->fixtures.DIRECTORY_SEPARATOR.$type);
        File::put($this->fixtures.DIRECTORY_SEPARATOR.$type.DIRECTORY_SEPARATOR.$version.'.json', json_encode([
            'title' => $type === 'terms' ? 'Términos de prueba' : ucfirst($type).' de prueba',
            'summary' => "Resumen {$version}",
            'requires_acceptance' => $requiresAcceptance,
            'intro' => 'Introducción de {{owner_name}}',
            'sections' => [[
                'id' => 'uno',
                'title' => 'Sección',
                'blocks' => [['type' => 'p', 'text' => $text]],
            ]],
        ], JSON_UNESCAPED_UNICODE));
    }

    private function assertThrowsMessage(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Se esperaba que la operación fuera rechazada.');
    }
}
