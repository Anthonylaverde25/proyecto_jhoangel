<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Core\Enums\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\McpTestCase;

/**
 * WhatsApp share and notification tracking for tasks:
 * - Only OWNER and ADMIN can build the share message and record notifications.
 * - Message includes company name, recipient first name, description, urgency, schedule, and providers.
 * - Completed tasks cannot be shared or recorded as notified.
 * - FOREMAN and VETERINARIAN receive 403 on both endpoints.
 */
class TaskWhatsAppShareTest extends McpTestCase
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

    public function test_owner_and_admin_can_build_whatsapp_share_and_record_notification_for_unlinked_staff(): void
    {
        $fieldWorkerId = $this->createEmployee('Carlos', 'Peón', '+5491138765700');
        $admin = $this->createMember('admin-wa@test.local', SystemRole::ADMIN);

        $taskId = (int) $this->callWith($admin['token'], 'POST', '/tasks', [
            'description' => 'Revisar aguada del potrero 5',
            'urgency' => 'very_urgent',
            'employee_id' => $fieldWorkerId,
            'scheduled_for' => '2026-12-20',
        ])->assertCreated()->json('data.id');

        $shareResponse = $this->callWith($admin['token'], 'GET', "/tasks/{$taskId}/whatsapp-share")
            ->assertOk()
            ->assertJsonPath('task_id', $taskId)
            ->assertJsonPath('employee.id', $fieldWorkerId)
            ->assertJsonPath('employee.name', 'Carlos Peón')
            ->assertJsonPath('employee.phone', '+5491138765700')
            ->assertJsonPath('whatsapp_phone', '5491138765700');

        $message = (string) $shareResponse->json('message');
        $this->assertStringContainsString($this->company->name, $message);
        $this->assertStringContainsString('Hola Carlos,', $message);
        $this->assertStringContainsString('Revisar aguada del potrero 5', $message);
        $this->assertStringContainsString('Muy urgente', $message);
        $this->assertStringContainsString('20/12/2026', $message);
        $this->assertStringStartsWith('https://api.whatsapp.com/send?phone=5491138765700&text=', (string) $shareResponse->json('whatsapp_url'));

        $this->callWith($this->sessionToken, 'POST', "/tasks/{$taskId}/whatsapp-notified", [
            'employee_id' => $fieldWorkerId,
        ])
            ->assertOk()
            ->assertJsonPath('data.notified_employee.id', $fieldWorkerId)
            ->assertJsonPath('data.notified_employee.name', 'Carlos Peón');

        $listed = $this->callWith($this->sessionToken, 'GET', "/tasks/{$taskId}")
            ->assertOk()
            ->json('data');

        $this->assertNotNull($listed['notified_at']);
    }

    public function test_foreman_and_veterinarian_cannot_access_whatsapp_share_or_record_notification(): void
    {
        $empId = $this->createEmployee('Juan', 'Encargado', '+5491138765700');
        $foreman = $this->createMember('foreman-wa@test.local', SystemRole::FOREMAN, $empId);
        $vet = $this->createMember('vet-wa@test.local', SystemRole::VETERINARIAN);

        $taskId = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', [
            'description' => 'Controlar alambrado sur',
            'employee_id' => $empId,
        ])->assertCreated()->json('data.id');

        $this->callWith($foreman['token'], 'GET', "/tasks/{$taskId}/whatsapp-share")->assertForbidden();
        $this->callWith($foreman['token'], 'POST', "/tasks/{$taskId}/whatsapp-notified", ['employee_id' => $empId])->assertForbidden();

        $this->callWith($vet['token'], 'GET', "/tasks/{$taskId}/whatsapp-share")->assertForbidden();
        $this->callWith($vet['token'], 'POST', "/tasks/{$taskId}/whatsapp-notified", ['employee_id' => $empId])->assertForbidden();
    }

    public function test_completed_unassigned_and_invalid_phone_tasks_are_rejected_with_422(): void
    {
        $validEmp = $this->createEmployee('Ana', 'Campo', '+5491138765700');
        $badPhoneEmp = $this->createEmployee('Luis', 'SinTel', '123');

        $unassignedTaskId = (int) $this->callWith($this->sessionToken, 'POST', '/tasks', [
            'description' => 'Cotizar fardos',
        ])->assertCreated()->json('data.id');

        // Unassigned without query employee_id -> 422
        $this->callWith($this->sessionToken, 'GET', "/tasks/{$unassignedTaskId}/whatsapp-share")
            ->assertStatus(422);

        // Unassigned with explicit employee_id -> 200
        $this->callWith($this->sessionToken, 'GET', "/tasks/{$unassignedTaskId}/whatsapp-share?employee_id={$validEmp}")
            ->assertOk()
            ->assertJsonPath('employee.id', $validEmp);

        // Invalid phone -> 422
        $this->callWith($this->sessionToken, 'GET', "/tasks/{$unassignedTaskId}/whatsapp-share?employee_id={$badPhoneEmp}")
            ->assertStatus(422);

        // Completed task -> 422 on both endpoints
        $this->callWith($this->sessionToken, 'PATCH', "/tasks/{$unassignedTaskId}", ['status' => 'completed'])
            ->assertOk();

        $this->callWith($this->sessionToken, 'GET', "/tasks/{$unassignedTaskId}/whatsapp-share?employee_id={$validEmp}")
            ->assertStatus(422);

        $this->callWith($this->sessionToken, 'POST', "/tasks/{$unassignedTaskId}/whatsapp-notified", ['employee_id' => $validEmp])
            ->assertStatus(422);
    }
}
