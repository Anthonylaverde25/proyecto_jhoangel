<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Core\Enums\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\McpTestCase;

/**
 * Authorization rules for tasks:
 * - OWNER and ADMIN manage all tasks (create, edit, complete/reopen, delete, WhatsApp notify).
 * - FOREMAN receives tasks and can only complete/reopen tasks assigned to themselves.
 * - FOREMAN cannot create tasks (even for themselves), edit fields, delete, or notify via WhatsApp.
 * - VETERINARIAN cannot write or notify tasks at all.
 */
class TaskAuthorizationTest extends McpTestCase
{
    private function createEmployee(string $firstName, string $lastName, string $phone): int
    {
        return (int) DB::table('employees')->insertGetId([
            'company_id' => $this->company->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => $phone,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{user: User, token: string, employeeId: ?int} */
    private function createMember(string $email, SystemRole $role, ?int $employeeId = null): array
    {
        $user = User::factory()->create(['email' => $email, 'name' => $email]);
        $this->linkUserToCompany($user, $this->company->id, $role);

        if ($employeeId !== null) {
            DB::table('company_user')
                ->where('company_id', $this->company->id)
                ->where('user_id', $user->id)
                ->update(['employee_id' => $employeeId]);
        }

        return [
            'user' => $user,
            'token' => $user->createToken('session')->plainTextToken,
            'employeeId' => $employeeId,
        ];
    }

    public function test_foreman_can_only_complete_and_reopen_their_own_assigned_tasks(): void
    {
        $emp1 = $this->createEmployee('Juan', 'Encargado', '+549110000001');
        $emp2 = $this->createEmployee('Pedro', 'Encargado', '+549110000002');
        $foreman1 = $this->createMember('foreman1@test.local', SystemRole::FOREMAN, $emp1);
        $foreman2 = $this->createMember('foreman2@test.local', SystemRole::FOREMAN, $emp2);

        $taskFor1 = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', [
            'description' => 'Revisar alambrado norte',
            'employee_id' => $emp1,
        ])->assertCreated()->json('data.id');

        $unassignedTask = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', [
            'description' => 'Cotizar sal mineral',
        ])->assertCreated()->json('data.id');

        // Foreman 2 cannot complete Foreman 1's task, nor unassigned task, nor edit/reassign/delete it.
        $this->callWith($foreman2['token'], 'PATCH', '/tasks/' . $taskFor1, ['status' => 'completed'])->assertForbidden();
        $this->callWith($foreman2['token'], 'PATCH', '/tasks/' . $unassignedTask, ['status' => 'completed'])->assertForbidden();
        $this->callWith($foreman2['token'], 'PATCH', '/tasks/' . $taskFor1, ['employee_id' => $emp2])->assertForbidden();
        $this->callWith($foreman2['token'], 'PATCH', '/tasks/' . $taskFor1, ['status' => 'completed', 'employee_id' => $emp2])->assertForbidden();
        $this->callWith($foreman2['token'], 'DELETE', '/tasks/' . $taskFor1)->assertForbidden();

        // Foreman 1 CAN complete and reopen their own task, but cannot edit fields or delete it.
        $this->callWith($foreman1['token'], 'PATCH', '/tasks/' . $taskFor1, ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->callWith($foreman1['token'], 'PATCH', '/tasks/' . $taskFor1, ['status' => 'pending'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $this->callWith($foreman1['token'], 'PATCH', '/tasks/' . $taskFor1, ['urgency' => 'not_urgent'])->assertForbidden();
        $this->callWith($foreman1['token'], 'PATCH', '/tasks/' . $taskFor1, ['description' => 'Otra cosa'])->assertForbidden();
        $this->callWith($foreman1['token'], 'DELETE', '/tasks/' . $taskFor1)->assertForbidden();
    }

    public function test_foreman_cannot_create_tasks_even_for_themselves(): void
    {
        $emp1 = $this->createEmployee('Juan', 'Encargado', '+549110000001');
        $emp2 = $this->createEmployee('Pedro', 'Encargado', '+549110000002');
        $foreman1 = $this->createMember('foreman1@test.local', SystemRole::FOREMAN, $emp1);

        // Forbidden: self, another employee, unassigned, and AI channel
        $this->callWith($foreman1['token'], 'POST', '/tasks', [
            'description' => 'Chequear molino potrero 3',
            'employee_id' => $emp1,
        ])->assertForbidden();

        $this->callWith($foreman1['token'], 'POST', '/tasks/ai', [
            'description' => 'Chequear molino potrero 3',
            'employee_id' => $emp1,
        ])->assertForbidden();

        $this->callWith($foreman1['token'], 'POST', '/tasks', [
            'description' => 'Asignada a otro',
            'employee_id' => $emp2,
        ])->assertForbidden();

        $this->callWith($foreman1['token'], 'POST', '/tasks', [
            'description' => 'Sin responsable',
        ])->assertForbidden();
    }

    public function test_admin_can_manage_and_complete_any_task_including_unlinked_staff(): void
    {
        $fieldWorkerId = $this->createEmployee('Carlos', 'Peón', '+549110000009');
        $admin = $this->createMember('admin@test.local', SystemRole::ADMIN);

        $taskId = (int) $this->callWith($admin['token'], 'POST', '/tasks', [
            'description' => 'Vacunar lote 7',
            'urgency' => 'urgent',
            'employee_id' => $fieldWorkerId,
        ])->assertCreated()->json('data.id');

        $this->callWith($admin['token'], 'PATCH', '/tasks/' . $taskId, [
            'status' => 'completed',
            'urgency' => 'very_urgent',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.urgency', 'very_urgent');

        $this->callWith($admin['token'], 'DELETE', '/tasks/' . $taskId)->assertNoContent();
    }

    public function test_ai_route_enforces_the_same_ownership_rules_for_foreman(): void
    {
        $emp1 = $this->createEmployee('Juan', 'Encargado', '+549110000001');
        $emp2 = $this->createEmployee('Pedro', 'Encargado', '+549110000002');
        $foreman1 = $this->createMember('foreman1@test.local', SystemRole::FOREMAN, $emp1);
        $foreman2 = $this->createMember('foreman2@test.local', SystemRole::FOREMAN, $emp2);

        $taskFor1 = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', [
            'description' => 'Arreglar tranquera',
            'employee_id' => $emp1,
        ])->assertCreated()->json('data.id');

        $this->callWith($foreman2['token'], 'PATCH', '/tasks/' . $taskFor1 . '/ai', ['status' => 'completed'])
            ->assertForbidden();

        $this->callWith($foreman1['token'], 'PATCH', '/tasks/' . $taskFor1 . '/ai', ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
    }

    public function test_veterinarian_cannot_create_update_or_delete_tasks(): void
    {
        $vet = $this->createMember('vet@test.local', SystemRole::VETERINARIAN);
        $taskId = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', [
            'description' => 'Revisar aguada',
        ])->assertCreated()->json('data.id');

        $this->callWith($vet['token'], 'POST', '/tasks', ['description' => 'Intento vet'])->assertForbidden();
        $this->callWith($vet['token'], 'PATCH', '/tasks/' . $taskId, ['status' => 'completed'])->assertForbidden();
        $this->callWith($vet['token'], 'DELETE', '/tasks/' . $taskId)->assertForbidden();
    }
}
