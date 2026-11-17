<?php

declare(strict_types=1);

namespace Tests\Feature\AiActivity;

use App\Core\Enums\SystemRole;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\McpConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\McpTestCase;

/**
 * Traceability of AI writes (ai_client_writes): the channel comes from the token (session token on an
 * AI route = assistant; a connection = mcp or whatsapp by its source), the trace is written with the
 * record or not at all, and Configuración → Registros de IA lists it.
 */
class AiClientWritesTest extends McpTestCase
{
    public function test_a_session_token_on_an_ai_route_is_the_in_app_assistant(): void
    {
        $id = (int) $this->callWith($this->sessionToken, 'POST', '/tasks/ai', ['description' => 'Llamar al herrero el lunes'])
            ->assertCreated()
            ->json('data.id');

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame('assistant', $trace->channel);
        $this->assertSame('task.create', $trace->action);
        $this->assertSame(['task', $id], [$trace->subject_type, (int) $trace->subject_id]);
        $this->assertSame('Llamar al herrero el lunes', $trace->subject_label);
        $this->assertSame((int) $this->user->id, (int) $trace->user_id);
        $this->assertNull($trace->mcp_connection_id);
    }

    public function test_the_screen_routes_leave_no_trace(): void
    {
        $id = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', ['description' => 'Tarea de la pantalla'])
            ->assertCreated()
            ->json('data.id');
        $this->callWith($this->sessionToken, 'PATCH', '/tasks/' . $id, ['urgency' => 'urgent'])->assertOk();

        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_an_edit_by_ai_is_traced_as_such(): void
    {
        $id = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', ['description' => 'Pedir rollos'])->json('data.id');
        $connection = $this->issueManualConnection();

        $this->callWith($connection['token'], 'PATCH', '/tasks/' . $id . '/ai', ['urgency' => 'very_urgent'])->assertOk();

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['mcp', 'task.update', $id], [$trace->channel, $trace->action, (int) $trace->subject_id]);
        $this->assertSame($connection['id'], (int) $trace->mcp_connection_id);
    }

    public function test_an_external_client_is_mcp_with_its_connection(): void
    {
        $caravan = $this->caravan('TRZ-W-01');
        $connection = $this->issueManualConnection('Claude oficina');

        $this->callWith($connection['token'], 'POST', "/caravans/{$caravan->id}/ai-weighing", ['weight' => 312.5, 'weighing_date' => '2026-10-01'])
            ->assertCreated();

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['mcp', 'weighing.record'], [$trace->channel, $trace->action]);
        $this->assertSame(['caravan', (int) $caravan->id, 'TRZ-W-01'], [$trace->subject_type, (int) $trace->subject_id, $trace->subject_label]);
        $this->assertSame('312,5 kg el 01/10/2026', $trace->summary);
        $this->assertSame(312.5, json_decode((string) $trace->details, true)['new_weight']);
        $this->assertSame($connection['id'], (int) $trace->mcp_connection_id);
    }

    public function test_a_whatsapp_connection_is_whatsapp(): void
    {
        $batch = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote Trazas', 'is_active' => true]);
        $caravan = $this->caravan('TRZ-D-01', $batch->id);
        $cause = DB::table('death_causes')->where('is_active', true)->orderBy('id')->first(['id', 'name']);

        $this->callWith($this->whatsappToken(), 'POST', "/caravans/{$caravan->id}/ai-death", [
            'death_date' => now()->toDateString(),
            'death_cause_id' => $cause->id,
        ])->assertCreated();

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['whatsapp', 'death.record'], [$trace->channel, $trace->action]);
        $this->assertStringContainsString($cause->name, $trace->summary);
        $this->assertStringContainsString('estaba en Lote Trazas', $trace->summary);
    }

    public function test_a_refused_write_leaves_no_trace(): void
    {
        $caravan = $this->caravan('TRZ-W-02');
        $body = ['weight' => 300, 'weighing_date' => '2026-10-01'];

        $this->callWith($this->sessionToken, 'POST', "/caravans/{$caravan->id}/ai-weighing", $body)->assertCreated();
        // The same weighing again is refused as a duplicate: nothing recorded, nothing traced.
        $this->callWith($this->sessionToken, 'POST', "/caravans/{$caravan->id}/ai-weighing", $body)->assertStatus(422);

        $this->assertSame(1, DB::table('ai_client_writes')->count());
    }

    public function test_a_category_change_to_where_the_animal_already_is_leaves_no_trace(): void
    {
        $caravan = $this->caravan('TRZ-C-01');
        $torito = (int) DB::table('animal_categories')->where('code', 'TORITO')->value('id');
        $body = ['category_id' => $torito, 'cause' => 'MANAGEMENT_DECISION', 'occurred_on' => '2026-10-01'];

        $this->callWith($this->sessionToken, 'POST', "/caravans/{$caravan->id}/ai-category-change", $body)->assertCreated();
        $this->callWith($this->sessionToken, 'POST', "/caravans/{$caravan->id}/ai-category-change", $body)->assertCreated();

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame('category.change', $trace->action);
        $this->assertStringEndsWith('→ ' . DB::table('animal_categories')->where('id', $torito)->value('name'), $trace->summary);
    }

    public function test_the_settings_view_lists_and_filters_the_traces(): void
    {
        $this->callWith($this->sessionToken, 'POST', '/tasks/ai', ['description' => 'Desde el asistente'])->assertCreated();
        $this->callWith($this->issueManualConnection('Gemini casa')['token'], 'POST', '/tasks/ai', ['description' => 'Desde Gemini'])->assertCreated();

        $this->callWith($this->sessionToken, 'GET', '/ai-activity')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.channel_counts', ['assistant' => 1, 'mcp' => 1, 'whatsapp' => 0])
            ->assertJsonPath('data.0.subject.label', 'Desde Gemini')
            ->assertJsonPath('data.0.channel.code', 'mcp')
            ->assertJsonPath('data.0.channel.label', 'Cliente de IA (MCP)')
            ->assertJsonPath('data.0.action.label', 'Tarea creada')
            ->assertJsonPath('data.0.connection.name', 'Gemini casa')
            ->assertJsonPath('data.0.user.name', $this->user->name)
            ->assertJsonPath('data.1.channel.code', 'assistant')
            ->assertJsonPath('data.1.connection', null);

        $this->callWith($this->sessionToken, 'GET', '/ai-activity?channel=assistant')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.channel_counts.mcp', 1)
            ->assertJsonPath('data.0.subject.label', 'Desde el asistente');

        $this->callWith($this->sessionToken, 'GET', '/ai-activity?search=gemini')->assertOk()->assertJsonPath('meta.total', 1);
        $this->callWith($this->sessionToken, 'GET', '/ai-activity?channel=fax')->assertUnprocessable();
    }

    public function test_the_foreman_cannot_see_the_traces(): void
    {
        $foreman = User::create(['name' => 'Encargado', 'email' => 'encargado-' . uniqid() . '@prueba.com', 'password' => bcrypt('secret123')]);
        $this->linkUserToCompany($foreman, (int) $this->company->id, SystemRole::FOREMAN);

        $this->callWith($foreman->createToken('session')->plainTextToken, 'GET', '/ai-activity')->assertForbidden();
    }

    private function caravan(string $identification, ?int $batchId = null): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id, 'batch_id' => $batchId, 'identification' => $identification, 'sex' => 'M', 'teeth' => 0,
        ]);
    }

    /** The token of one WhatsApp turn, as ProcessWhatsAppMessageUseCase mints it on the conversation's connection. */
    private function whatsappToken(): string
    {
        $token = $this->user->createToken('whatsapp-turn', ['mcp:read'], now()->addMinutes(15));
        McpConnection::create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'source' => McpConnection::SOURCE_WHATSAPP,
            'personal_access_token_id' => $token->accessToken->getKey(),
            'name' => 'WhatsApp',
            'expires_at' => now()->addDays(180),
        ]);

        return $token->plainTextToken;
    }
}
