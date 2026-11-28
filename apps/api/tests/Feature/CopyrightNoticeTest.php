<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\CopyrightNotice;
use App\Models\User;
use App\Notifications\CopyrightNoticeMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CopyrightNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => 'https://charbook.test']);
        foreach (['admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_the_notice_form_requires_the_legal_elements(): void
    {
        $this->postJson('/api/copyright-notices', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'content_url', 'work_description', 'facts', 'filer_name', 'filer_capacity',
                'email', 'address', 'sworn_statement', 'penalty_acknowledged',
            ]);

        $this->postJson('/api/copyright-notices', $this->notice(['content_url' => 'https://otro-sitio.com/obra']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['content_url']);

        $this->postJson('/api/copyright-notices', $this->notice(['filer_capacity' => 'representative']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['represented_name']);

        $this->postJson('/api/copyright-notices', $this->notice(['website' => 'http://spam.example']))
            ->assertUnprocessable();

        $this->assertSame(0, CopyrightNotice::count());
    }

    public function test_full_notice_takedown_and_counter_notice_flow(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['email' => 'autora@example.com']);
        $book = Book::factory()->create(['creator_id' => $owner->id, 'slug' => 'obra-reportada']);

        $reference = $this->postJson('/api/copyright-notices', $this->notice([
            'content_url' => 'https://charbook.test/libro/obra-reportada/capitulo/2',
        ]))->assertCreated()->json('data.reference');

        $notice = CopyrightNotice::where('reference', $reference)->firstOrFail();
        $this->assertSame($book->id, (int) $notice->book_id);
        $this->assertSame($owner->id, (int) $notice->content_owner_id);
        $this->assertDatabaseHas('admin_alerts', ['code' => 'legal.copyright_notice.'.$reference]);
        Notification::assertSentTo(new AnonymousNotifiable, CopyrightNoticeMessage::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'titular@example.com' && $n->recipientName === '');

        $this->postJson("/api/copyright-notices/{$reference}/counter", $this->counter())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reference']);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->patchJson("/api/admin/copyright-notices/{$notice->id}", ['status' => 'content_removed', 'notes' => 'Cumple requisitos; obra oculta.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'content_removed');
        Notification::assertSentTo($owner, CopyrightNoticeMessage::class);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'copyright.notice_update', 'entity_label' => $reference]);

        $this->postJson("/api/copyright-notices/{$reference}/counter", $this->counter())->assertCreated();
        $this->assertSame('counter_received', $notice->fresh()->status);
        $firstCounterAt = $notice->fresh()->counter_received_at;

        $this->patchJson("/api/admin/copyright-notices/{$notice->id}", ['status' => 'content_removed', 'notes' => 'Prueba un juicio; se mantiene retirado.'])->assertOk();
        $this->postJson("/api/copyright-notices/{$reference}/counter", $this->counter())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reference']);
        $this->assertTrue($notice->fresh()->counter_received_at->equalTo($firstCounterAt));
        Notification::assertSentToTimes($owner, CopyrightNoticeMessage::class, 1);
        $this->assertSame('public_domain', $notice->fresh()->counter_notice['basis']);
        Notification::assertSentToTimes(new AnonymousNotifiable, CopyrightNoticeMessage::class, 2);

        $this->getJson('/api/admin/copyright-notices?status=content_removed')
            ->assertOk()
            ->assertJsonPath('data.0.reference', $reference)
            ->assertJsonPath('data.0.counter_notice.basis_label', 'La obra es de dominio público');
    }

    public function test_readers_cannot_manage_notices(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/copyright-notices')->assertForbidden();
    }

    private function notice(array $overrides = []): array
    {
        return array_merge([
            'content_url' => 'https://charbook.test/libro/alguna-obra',
            'work_description' => 'Mi novela publicada en 2021, registrada en Indautor.',
            'facts' => 'El capítulo 2 reproduce sin permiso dos capítulos completos de mi novela.',
            'filer_name' => 'Laura Titular',
            'filer_capacity' => 'holder',
            'email' => 'titular@example.com',
            'address' => 'Calle Falsa 123, Ciudad de México',
            'sworn_statement' => true,
            'penalty_acknowledged' => true,
        ], $overrides);
    }

    private function counter(): array
    {
        return [
            'filer_name' => 'Autora Original',
            'filer_capacity' => 'holder',
            'email' => 'autora@example.com',
            'address' => 'Avenida Siempre Viva 742, Guadalajara',
            'basis' => 'public_domain',
            'justification' => 'El texto es de un autor fallecido en 1910, por lo que está en dominio público en México.',
            'sworn_statement' => true,
            'penalty_acknowledged' => true,
        ];
    }
}
