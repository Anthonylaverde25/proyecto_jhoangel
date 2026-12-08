<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\McpTestCase;

/**
 * Task lifecycle status (pending / completed), status filtering, and company-scoped deletion.
 */
class TaskStatusAndDeleteTest extends McpTestCase
{
    /** @param array<string, mixed> $payload */
    private function createTask(array $payload = []): int
    {
        return (int) $this->callWith($this->sessionToken, 'POST', '/tasks', ['description' => 'Revisar molino', ...$payload])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.completed_at', null)
            ->json('data.id');
    }

    public function test_completes_and_reopens_a_task_updating_completed_at(): void
    {
        $id = $this->createTask(['urgency' => 'urgent']);

        $completed = $this->callWith($this->sessionToken, 'PATCH', '/tasks/' . $id, ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertNotNull($completed->json('data.completed_at'));

        $this->callWith($this->sessionToken, 'PATCH', '/tasks/' . $id, ['status' => 'pending'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.completed_at', null);
    }

    public function test_filters_and_orders_pending_before_completed(): void
    {
        $completedId = $this->createTask(['description' => 'Tarea muy urgente terminada', 'urgency' => 'very_urgent']);
        $pendingId = $this->createTask(['description' => 'Tarea normal pendiente', 'urgency' => 'not_urgent']);

        $this->callWith($this->sessionToken, 'PATCH', '/tasks/' . $completedId, ['status' => 'completed'])
            ->assertOk();

        $all = $this->callWith($this->sessionToken, 'GET', '/tasks')->assertOk();
        $this->assertSame([$pendingId, $completedId], array_column($all->json('data'), 'id'));

        $onlyPending = $this->callWith($this->sessionToken, 'GET', '/tasks?status=pending')->assertOk();
        $this->assertSame([$pendingId], array_column($onlyPending->json('data'), 'id'));

        $onlyCompleted = $this->callWith($this->sessionToken, 'GET', '/tasks?status=completed')->assertOk();
        $this->assertSame([$completedId], array_column($onlyCompleted->json('data'), 'id'));

        $this->callWith($this->sessionToken, 'GET', '/tasks?status=in_progress')->assertUnprocessable();
    }

    public function test_deletes_a_task_within_active_company_only(): void
    {
        $id = $this->createTask();

        $other = Company::create(['name' => 'Estancia Vecina', 'cuit' => '30-71888888-8']);
        $foreignId = DB::table('tasks')->insertGetId([
            'company_id' => $other->id,
            'description' => 'Ajena',
            'urgency' => 'not_urgent',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->callWith($this->sessionToken, 'DELETE', '/tasks/' . $foreignId)->assertNotFound();
        $this->assertDatabaseHas('tasks', ['id' => $foreignId]);

        $this->callWith($this->sessionToken, 'DELETE', '/tasks/' . $id)->assertNoContent();
        $this->assertDatabaseMissing('tasks', ['id' => $id]);

        $this->callWith($this->sessionToken, 'DELETE', '/tasks/' . $id)->assertNotFound();
    }

    public function test_mcp_token_can_complete_via_ai_route_but_cannot_delete(): void
    {
        $id = $this->createTask();
        $token = $this->issueManualConnection()['token'];

        $this->callWith($token, 'PATCH', '/tasks/' . $id . '/ai', ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->callWith($token, 'DELETE', '/tasks/' . $id)->assertForbidden();
        $this->assertDatabaseHas('tasks', ['id' => $id, 'status' => 'completed']);
    }
}
