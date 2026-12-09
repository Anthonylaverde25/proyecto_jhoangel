<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Core\Enums\SystemRole;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\Company;
use App\Models\Employee;
use App\Models\ServiceOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

class ServiceOrderWhatsAppShareTest extends VeterinaryTestCase
{
    private Batch $rodeo;
    private Batch $bullPaddock;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeo = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Rodeo Cría 1',
            'is_active' => true,
            'activity_id' => $cria->id,
        ]);
        $this->bullPaddock = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Torada Descanso',
            'is_active' => true,
            'activity_id' => $cria->id,
        ]);
    }

    public function test_returns_formatted_whatsapp_message_and_url_for_staff_member(): void
    {
        $this->cow('VAQ-001', $this->rodeo);
        $this->cow('VAQ-002', $this->rodeo);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);

        $orderId = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => '2026-08-01',
            'observations' => 'Revisar aguada antes de largar toros.',
            'lots' => [['batch_id' => $this->rodeo->id, 'male_caravan_ids' => [$bull->id], 'service_type' => 'single']],
        ])->assertStatus(201)->json('orders.0.id');

        $employee = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Carlos',
            'last_name' => 'Gómez',
            'phone' => '+54 9 11 5555-1234',
        ]);

        $response = $this->apiAs('GET', "/service-orders/{$orderId}/whatsapp-share?employee_id={$employee->id}")
            ->assertOk()
            ->assertJsonPath('order_id', $orderId)
            ->assertJsonPath('employee.id', $employee->id)
            ->assertJsonPath('employee.name', 'Carlos Gómez')
            ->assertJsonPath('employee.phone', '+54 9 11 5555-1234')
            ->assertJsonPath('whatsapp_phone', '5491155551234');

        $message = (string) $response->json('message');
        $url = (string) $response->json('whatsapp_url');

        $this->assertStringContainsString('Hola Carlos', $message);
        $this->assertStringContainsString('• *Lote:* Rodeo Cría 1', $message);
        $this->assertStringContainsString('ANTHONY-TORO-TEST-004', $message);
        $this->assertStringContainsString('VAQ-001, VAQ-002', $message);
        $this->assertStringContainsString('Revisar aguada antes de largar toros.', $message);
        $this->assertStringStartsWith('https://api.whatsapp.com/send?phone=5491155551234&text=', $url);
    }

    public function test_foreman_without_staff_view_permission_can_prepare_whatsapp_share(): void
    {
        $this->cow('VAQ-010', $this->rodeo);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);

        $orderId = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => '2026-08-01',
            'lots' => [['batch_id' => $this->rodeo->id, 'male_caravan_ids' => [$bull->id], 'service_type' => 'single']],
        ])->assertStatus(201)->json('orders.0.id');

        $employee = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Juan',
            'last_name' => 'Pérez',
            'phone' => '+54 9 11 4444-2222',
        ]);

        $foreman = User::create([
            'name' => 'Encargado Campo',
            'email' => 'encargado-wa@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->linkUserToCompany($foreman, $this->company->id, SystemRole::FOREMAN);

        $this->apiAsUser($foreman, 'GET', "/service-orders/{$orderId}/whatsapp-share?employee_id={$employee->id}")
            ->assertOk()
            ->assertJsonPath('whatsapp_phone', '5491144442222');
    }

    public function test_rejects_employee_from_other_company_and_invalid_phone_and_missing_order(): void
    {
        $this->cow('VAQ-020', $this->rodeo);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);

        $orderId = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => '2026-08-01',
            'lots' => [['batch_id' => $this->rodeo->id, 'male_caravan_ids' => [$bull->id], 'service_type' => 'single']],
        ])->assertStatus(201)->json('orders.0.id');

        $otherCompany = Company::create(['name' => 'Otra Estancia', 'cuit' => '30-71888888-8']);
        $foreignEmployee = Employee::create([
            'company_id' => $otherCompany->id,
            'first_name' => 'Ajeno',
            'last_name' => 'Staff',
            'phone' => '+54 9 11 3333-1111',
        ]);

        $this->apiAs('GET', "/service-orders/{$orderId}/whatsapp-share?employee_id={$foreignEmployee->id}")
            ->assertStatus(422);

        $badPhoneEmployee = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Sin',
            'last_name' => 'Telefono',
            'phone' => '123',
        ]);

        $this->apiAs('GET', "/service-orders/{$orderId}/whatsapp-share?employee_id={$badPhoneEmployee->id}")
            ->assertStatus(422);

        $validEmployee = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Valido',
            'last_name' => 'Staff',
            'phone' => '+54 9 11 7777-8888',
        ]);

        $this->apiAs('GET', "/service-orders/999999/whatsapp-share?employee_id={$validEmployee->id}")
            ->assertStatus(404);
    }

    public function test_includes_controlled_service_distribution_in_message(): void
    {
        $cowA = $this->cow('CTRL-A', $this->rodeo);
        $cowB = $this->cow('CTRL-B', $this->rodeo);
        $bullA = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $bullB = $this->bullIn('ANTHONY-TORO-TEST-005', $this->bullPaddock);

        $order = ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->rodeo->id,
            'code' => 'SO-CTRL-001',
            'status' => 'APPROVED',
            'kind' => 'ISSUED',
            'service_type' => 'multi',
            'service_method' => 'NATURAL',
            'is_controlled_service' => true,
            'planned_start_date' => '2026-08-01',
            'actual_start_date' => '2026-08-01',
            'requested_by_user_id' => $this->user->id,
        ]);
        \App\Models\ServiceOrderBatch::forOrder($order, (int) $order->batch_id);

        foreach ([$bullA, $bullB] as $bull) {
            DB::table('service_order_males')->insert([
                'company_id' => $this->company->id,
                'service_order_id' => $order->id,
                'male_caravan_id' => $bull->id,
                'status' => 'ACTIVE',
                'joined_at' => '2026-08-01',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('service_order_females')->insert([
            [
                'company_id' => $this->company->id,
                'service_order_id' => $order->id,
                'female_caravan_id' => $cowA->id,
                'assigned_male_caravan_id' => $bullA->id,
                'exposed_from' => '2026-08-01',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'company_id' => $this->company->id,
                'service_order_id' => $order->id,
                'female_caravan_id' => $cowB->id,
                'assigned_male_caravan_id' => $bullB->id,
                'exposed_from' => '2026-08-01',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $employee = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'María',
            'last_name' => 'López',
            'phone' => '+54 9 11 9999-0000',
        ]);

        $message = (string) $this->apiAs('GET', "/service-orders/{$order->id}/whatsapp-share?employee_id={$employee->id}")
            ->assertOk()
            ->json('message');

        $this->assertStringContainsString('Servicio controlado', $message);
        $this->assertStringContainsString('*Toro ANTHONY-TORO-TEST-004:* CTRL-A', $message);
        $this->assertStringContainsString('*Toro ANTHONY-TORO-TEST-005:* CTRL-B', $message);
    }

    private function cow(string $tag, Batch $batch): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $batch->id,
            'identification' => $tag,
            'sex' => 'H',
            'teeth' => 4,
        ]);
    }

    private function bullIn(string $tag, Batch $batch): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $tag)
            ->firstOrFail();
        $bull->update(['batch_id' => $batch->id]);

        return $bull;
    }
}
