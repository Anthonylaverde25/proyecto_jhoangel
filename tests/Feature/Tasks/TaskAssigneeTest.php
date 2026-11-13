<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\McpTestCase;

/** A task scheduled for an employee of the same company and for a day; both optional. */
class TaskAssigneeTest extends McpTestCase
{
    public function test_a_task_is_scheduled_for_an_employee_and_a_day(): void
    {
        $juan = $this->employee((int) $this->company->id, 'Juan', 'Pérez');

        $id = $this->callWith($this->sessionToken, 'POST', '/tasks', [
            'description' => 'Revisar el bebedero del lote 4',
            'employee_id' => $juan,
            'scheduled_for' => '2026-11-20',
        ])
            ->assertCreated()
            ->assertJsonPath('data.assignee', ['id' => $juan, 'name' => 'Juan Pérez'])
            ->assertJsonPath('data.scheduled_for', '2026-11-20')
            ->json('data.id');

        // Filtered by its employee.
        $this->assertSame([$id], array_column(
            $this->callWith($this->sessionToken, 'GET', '/tasks?employee_id=' . $juan)->assertOk()->json('data'),
            'id'
        ));

        // Unassigned and unscheduled with null; other fields untouched.
        $this->callWith($this->sessionToken, 'PATCH', "/tasks/{$id}", ['employee_id' => null, 'scheduled_for' => null])
            ->assertOk()
            ->assertJsonPath('data.assignee', null)
            ->assertJsonPath('data.scheduled_for', null)
            ->assertJsonPath('data.description', 'Revisar el bebedero del lote 4');

        // Editing only the text keeps the assignee.
        $this->callWith($this->sessionToken, 'PATCH', "/tasks/{$id}", ['employee_id' => $juan])->assertOk();
        $this->callWith($this->sessionToken, 'PATCH', "/tasks/{$id}", ['description' => 'Revisar bebedero'])
            ->assertOk()
            ->assertJsonPath('data.assignee.id', $juan);
    }

    public function test_the_employee_must_belong_to_the_active_company(): void
    {
        $other = Company::create(['name' => 'Estancia Vecina', 'cuit' => '30-71888888-8']);
        $stranger = $this->employee((int) $other->id, 'Ajeno', 'Vecino');

        $this->callWith($this->sessionToken, 'POST', '/tasks', ['description' => 'Vacunar terneros', 'employee_id' => $stranger])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');
    }

    public function test_the_staff_selector_is_open_and_carries_no_contact_data(): void
    {
        $juan = $this->employee((int) $this->company->id, 'Juan', 'Pérez');

        $options = $this->callWith($this->sessionToken, 'GET', '/employees/options')->assertOk()->json('data');

        $this->assertContains(['id' => $juan, 'name' => 'Juan Pérez'], $options);
    }

    private function employee(int $companyId, string $firstName, string $lastName): int
    {
        return (int) DB::table('employees')->insertGetId([
            'company_id' => $companyId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => '+54 9 11 5555-0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
