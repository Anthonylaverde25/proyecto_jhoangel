<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Models\Caravan;
use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * RestrictMcpTokenScope: an AI client token reads, only in its company, and never manages
 * connections; session tokens are untouched.
 */
class McpTokenScopeTest extends McpTestCase
{
    private string $mcpToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mcpToken = $this->issueManualConnection()['token'];
    }

    public function test_reads_in_the_company_of_the_connection(): void
    {
        $this->callWith($this->mcpToken, 'GET', '/dashboard/herd-summary')->assertOk();
    }

    public function test_never_reads_where_the_field_is(): void
    {
        $this->callWith($this->mcpToken, 'GET', '/paddocks/boundaries')
            ->assertForbidden()
            ->assertJsonPath('message', 'La ubicación del campo no se comparte con conexiones de IA.');
        $this->callWith($this->mcpToken, 'GET', '/paddocks')->assertOk();
    }

    public function test_cannot_write(): void
    {
        $before = DB::table('batches')->count();

        $this->callWith($this->mcpToken, 'POST', '/batches', ['name' => 'Lote IA'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Una conexión de IA sólo puede consultar y registrar lo permitido; esta acción se hace desde el sistema.');

        $this->assertSame($before, DB::table('batches')->count());
    }

    public function test_may_record_a_weighing_only_through_the_ai_route(): void
    {
        $caravan = Caravan::create(['company_id' => $this->company->id, 'identification' => 'MCP-W-01', 'sex' => 'M', 'teeth' => 0]);
        $body = ['weight' => 300, 'weighing_date' => '2026-10-01'];

        $this->callWith($this->mcpToken, 'POST', "/caravans/{$caravan->id}/ai-weighing", $body)
            ->assertCreated()
            ->assertJsonPath('data.new_weight', 300);

        $this->callWith($this->mcpToken, 'POST', "/caravans/{$caravan->id}/weights", $body)->assertForbidden();
        $this->callWith($this->mcpToken, 'POST', '/caravans/bulk-weights', ['weights' => []])->assertForbidden();
        $this->assertSame(1, DB::table('caravan_weights')->where('caravan_id', $caravan->id)->count());
    }

    public function test_may_change_a_category_only_through_the_ai_route(): void
    {
        $caravan = Caravan::create(['company_id' => $this->company->id, 'identification' => 'MCP-C-01', 'sex' => 'M', 'teeth' => 0]);
        $torito = (int) DB::table('animal_categories')->where('code', 'TORITO')->value('id');
        $body = ['category_id' => $torito, 'cause' => 'MANAGEMENT_DECISION', 'occurred_on' => '2026-10-01'];

        $this->callWith($this->mcpToken, 'GET', "/caravans/{$caravan->id}/category-options")->assertOk();
        $this->callWith($this->mcpToken, 'POST', "/caravans/{$caravan->id}/ai-category-change", $body)->assertCreated();
        $this->callWith($this->mcpToken, 'POST', '/caravans/category-changes', [...$body, 'caravan_ids' => [$caravan->id]])->assertForbidden();

        $this->assertSame('AI', DB::table('caravan_category_changes')->where('caravan_id', $caravan->id)->value('source_type'));
    }

    public function test_may_register_a_death_only_through_the_ai_route_and_it_is_marked_as_ai(): void
    {
        $batch = \App\Models\Batch::create(['company_id' => $this->company->id, 'name' => 'Lote Campo IA', 'is_active' => true]);
        $caravan = Caravan::create([
            'company_id' => $this->company->id, 'batch_id' => $batch->id, 'identification' => 'MCP-D-01', 'sex' => 'M', 'teeth' => 0,
        ]);
        $cause = DB::table('death_causes')->where('is_active', true)->orderBy('id')->first(['id', 'name']);
        $body = ['death_date' => now()->toDateString(), 'death_cause_id' => $cause->id, 'observations' => 'Empastado'];

        $this->callWith($this->mcpToken, 'GET', '/death-causes')->assertOk();
        $this->callWith($this->mcpToken, 'POST', '/caravans/deaths', [...$body, 'caravan_ids' => [$caravan->id]])->assertForbidden();

        $this->callWith($this->mcpToken, 'POST', "/caravans/{$caravan->id}/ai-death", $body)
            ->assertCreated()
            ->assertJsonPath('data.identification', 'MCP-D-01')
            ->assertJsonPath('data.cause_name', $cause->name)
            ->assertJsonPath('data.from_batch_name', 'Lote Campo IA')
            ->assertJsonPath('data.death_batch_name', 'Lote de Muertes');

        $this->assertSame('AI', DB::table('caravan_deaths')->where('caravan_id', $caravan->id)->value('source'));

        // An animal dies once: a retry is refused, not recorded twice.
        $this->callWith($this->mcpToken, 'POST', "/caravans/{$caravan->id}/ai-death", $body)->assertStatus(422);
        $this->assertSame(1, DB::table('caravan_deaths')->where('caravan_id', $caravan->id)->count());
    }

    public function test_can_use_the_ai_consumption_routes_but_not_the_ones_of_the_screen(): void
    {
        // Reaches the use case (a validation error, not the gate), and never the screen's write.
        $this->callWith($this->mcpToken, 'POST', '/item-documents/ai-consumptions', [])->assertStatus(422);
        $this->callWith($this->mcpToken, 'GET', '/item-documents/ai-consumptions/preview')->assertStatus(422);

        $this->callWith($this->mcpToken, 'POST', '/item-documents/consumptions', [])->assertForbidden();
        $this->callWith($this->mcpToken, 'POST', '/item-documents/transfers', [])->assertForbidden();
        $this->callWith($this->mcpToken, 'POST', '/item-documents/1/reversal', [])->assertForbidden();
    }

    public function test_can_use_the_ai_entry_routes_but_not_the_ones_of_the_screen(): void
    {
        // Reaches the controller (validation or not found), never the gate.
        $this->assertNotSame(403, $this->callWith($this->mcpToken, 'POST', '/entry-orders/999999/ai-dtes', [])->status());
        $this->assertNotSame(403, $this->callWith($this->mcpToken, 'POST', '/entry-orders/999999/ai-receive', [])->status());
        $this->assertNotSame(403, $this->callWith($this->mcpToken, 'PUT', '/entry-orders/999999/dtes/1/ai-document', [])->status());
        $this->assertNotSame(403, $this->callWith($this->mcpToken, 'PATCH', '/entry-orders/999999/dtes/1/ai-head-count', [])->status());

        $this->callWith($this->mcpToken, 'POST', '/entry-orders/999999/dtes', [])->assertForbidden();
        $this->callWith($this->mcpToken, 'POST', '/entry-orders/999999/receive', [])->assertForbidden();
    }

    public function test_cannot_weigh_with_the_header_of_another_company(): void
    {
        $caravan = Caravan::create(['company_id' => $this->company->id, 'identification' => 'MCP-W-02', 'sex' => 'M', 'teeth' => 0]);
        $other = Company::create(['name' => 'Estancia Lejana', 'cuit' => '30-71777777-7']);
        $this->linkUserToCompany($this->user, $other->id);

        $this->callWith($this->mcpToken, 'POST', "/caravans/{$caravan->id}/ai-weighing", ['weight' => 300, 'weighing_date' => '2026-10-01'], companyId: $other->id)
            ->assertForbidden();

        $this->assertSame(0, DB::table('caravan_weights')->where('caravan_id', $caravan->id)->count());
    }

    public function test_cannot_read_another_company_even_if_the_user_belongs_to_it(): void
    {
        $other = Company::create(['name' => 'Estancia Vecina', 'cuit' => '30-71888888-8']);
        $this->linkUserToCompany($this->user, $other->id);

        $this->callWith($this->mcpToken, 'GET', '/dashboard/herd-summary', companyId: $other->id)
            ->assertForbidden()
            ->assertJsonPath('message', 'Esta conexión de IA pertenece a otra empresa.');
    }

    public function test_needs_the_company_header_even_on_routes_without_guard(): void
    {
        $this->callWith($this->mcpToken, 'GET', '/caravans', withCompany: false)->assertForbidden();
    }

    public function test_cannot_manage_connections_nor_reach_the_consent_endpoints(): void
    {
        $this->callWith($this->mcpToken, 'GET', '/mcp/connections')->assertForbidden();
        $this->callWith($this->mcpToken, 'GET', '/mcp/oauth/authorization-request')->assertForbidden();
    }

    public function test_session_tokens_keep_writing(): void
    {
        $this->callWith($this->sessionToken, 'POST', '/mcp/connections', ['name' => 'Gemini casa', 'ttl_days' => 30])
            ->assertCreated();
    }

    public function test_an_expired_token_is_rejected(): void
    {
        $this->travel(91)->days();

        $this->callWith($this->mcpToken, 'GET', '/dashboard/herd-summary')->assertUnauthorized();
    }

    public function test_session_endpoint_describes_the_connection(): void
    {
        $this->callWith($this->mcpToken, 'GET', '/mcp/session', withCompany: false)
            ->assertOk()
            ->assertJsonPath('company.id', $this->company->id)
            ->assertJsonPath('user.id', $this->user->id)
            ->assertJsonPath('abilities', ['mcp:read'])
            ->assertJsonPath('source', 'manual');
    }

    public function test_session_endpoint_refuses_session_tokens(): void
    {
        $this->callWith($this->sessionToken, 'GET', '/mcp/session')->assertForbidden();
    }
}
