<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Core\Enums\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/** "Configuración → Personal": the company's employees, each with its access when it has one. */
class CompanyEmployeesTest extends VeterinaryTestCase
{
    public function test_the_owner_lists_the_staff_of_the_active_company_only(): void
    {
        $this->as($this->user, 'POST', '/company/members', [
            'first_name' => 'Marta', 'last_name' => 'Ibáñez', 'phone' => '+54 9 11 5555-0300',
            'email' => 'marta@campo.com', 'password' => 'inicial123', 'role' => 'FOREMAN',
        ])->assertStatus(201);

        $otherCompany = (int) DB::table('companies')->insertGetId(['name' => 'Otro campo', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employees')->insert([
            ['company_id' => $this->company->id, 'first_name' => 'Pedro', 'last_name' => 'Acosta', 'phone' => '1', 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $otherCompany, 'first_name' => 'Ajeno', 'last_name' => 'Aaa', 'phone' => '2', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $all = $this->as($this->user, 'GET', '/company/employees')->assertOk()->json('data');

        // Ordered by last name; the other company's employee never shows.
        $this->assertNotContains('Ajeno', array_column($all, 'first_name'));
        $rows = array_values(array_filter($all, fn (array $row) => in_array($row['first_name'], ['Pedro', 'Marta'], true)));
        $this->assertSame(['Acosta', 'Ibáñez'], array_column($rows, 'last_name'));
        $this->assertNull($rows[0]['access']);
        $this->assertSame(['email' => 'marta@campo.com', 'role' => ['code' => 'FOREMAN', 'name' => 'Encargado']], $rows[1]['access']);
    }

    public function test_the_foreman_cannot_see_the_staff(): void
    {
        $foreman = User::create(['name' => 'Encargado', 'email' => 'enc-' . uniqid() . '@prueba.com', 'password' => bcrypt('secret123')]);
        $this->linkUserToCompany($foreman, (int) $this->company->id, SystemRole::FOREMAN);

        $this->as($foreman, 'GET', '/company/employees')
            ->assertForbidden()
            ->assertJsonPath('permissions', ['settings.staff.view']);
    }

    private function as(User $user, string $method, string $path, array $payload = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $payload);
    }
}
