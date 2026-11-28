<?php

namespace Tests\Feature;

use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupportTicketsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    }

    public function test_reader_creates_ticket_and_receives_a_follow_up_folio(): void
    {
        $reader = User::factory()->create();
        Sanctum::actingAs($reader);

        $response = $this->postJson('/api/me/support-tickets', [
            'subject' => 'No puedo abrir un capítulo',
            'category' => 'reading',
            'description' => 'La página queda cargando al intentar abrir el capítulo.',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.subject', 'No puedo abrir un capítulo')
            ->assertJsonPath('data.category', 'reading')
            ->assertJsonPath('data.status', SupportTicket::STATUS_OPEN);

        $ticket = SupportTicket::query()->sole();
        $folio = 'SOP-'.str_pad((string) $ticket->id, 6, '0', STR_PAD_LEFT);

        $response->assertJsonPath('data.folio', $folio);
        $this->assertSame($reader->id, $ticket->user_id);

        $this->getJson('/api/me/support-tickets')
            ->assertOk()
            ->assertJsonPath('data.0.folio', $folio)
            ->assertJsonPath('data.0.status', SupportTicket::STATUS_OPEN)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_reader_can_only_list_own_support_tickets(): void
    {
        $owner = User::factory()->create();
        $otherReader = User::factory()->create();
        $ticket = $this->ticket($owner);

        Sanctum::actingAs($otherReader);

        $this->getJson('/api/me/support-tickets')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        $this->assertDatabaseHas('support_tickets', ['id' => $ticket->id, 'user_id' => $owner->id]);
    }

    public function test_staff_can_update_ticket_and_reader_can_follow_its_status(): void
    {
        $reader = User::factory()->create();
        $ticket = $this->ticket($reader);

        Sanctum::actingAs($reader);
        $this->patchJson("/api/admin/support-tickets/{$ticket->id}", [
            'status' => SupportTicket::STATUS_RESOLVED,
            'staff_response' => 'La incidencia quedó corregida. Intenta de nuevo.',
        ])->assertForbidden();

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        Sanctum::actingAs($moderator);

        $this->getJson('/api/admin/support-tickets?status=open')
            ->assertOk()
            ->assertJsonPath('data.0.folio', $ticket->folio)
            ->assertJsonPath('data.0.user.id', $reader->id);

        $this->patchJson("/api/admin/support-tickets/{$ticket->id}", [
            'status' => SupportTicket::STATUS_IN_REVIEW,
            'staff_response' => 'Nota interna del equipo.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', SupportTicket::STATUS_IN_REVIEW)
            ->assertJsonPath('data.staff_response', null);

        $this->patchJson("/api/admin/support-tickets/{$ticket->id}", [
            'status' => SupportTicket::STATUS_RESOLVED,
            'staff_response' => 'La incidencia quedó corregida. Intenta de nuevo.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', SupportTicket::STATUS_RESOLVED)
            ->assertJsonPath('data.staff_response', 'La incidencia quedó corregida. Intenta de nuevo.')
            ->assertJsonStructure(['data' => ['resolved_at', 'resolver' => ['id', 'name']]]);

        Sanctum::actingAs($reader);
        $this->getJson('/api/me/support-tickets')
            ->assertOk()
            ->assertJsonPath('data.0.status', SupportTicket::STATUS_RESOLVED)
            ->assertJsonPath('data.0.staff_response', 'La incidencia quedó corregida. Intenta de nuevo.');
    }

    public function test_ticket_submission_requires_authentication_and_valid_details(): void
    {
        $this->postJson('/api/me/support-tickets', [])->assertUnauthorized();
        $this->getJson('/api/me/support-tickets')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/me/support-tickets', [
            'subject' => 'Bug',
            'category' => 'unknown',
            'description' => 'Corto',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['subject', 'category', 'description']);
    }

    public function test_staff_must_include_a_response_to_resolve_a_ticket(): void
    {
        $ticket = $this->ticket(User::factory()->create());
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        Sanctum::actingAs($moderator);

        $this->patchJson("/api/admin/support-tickets/{$ticket->id}", [
            'status' => SupportTicket::STATUS_RESOLVED,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['staff_response']);

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_OPEN,
        ]);
    }

    private function ticket(User $user): SupportTicket
    {
        return $user->supportTickets()->create([
            'subject' => 'No puedo abrir un capítulo',
            'category' => 'reading',
            'description' => 'La página queda cargando al intentar abrir el capítulo.',
            'status' => SupportTicket::STATUS_OPEN,
        ]);
    }
}
