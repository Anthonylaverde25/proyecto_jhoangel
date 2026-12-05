<?php

declare(strict_types=1);

namespace Tests\Feature\WeighingOrders;

use App\Core\Enums\WeighingTypeCode;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\Company;
use App\Models\Employee;
use App\Models\WeighingOrder;
use App\Models\WeighingType;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * End-to-end verification of staff responsibility, WhatsApp communication logging (blocking drafts,
 * executed, closed, and cancelled orders), and shift handover (`completed_by_employee_id`) on
 * weighing orders.
 */
final class WeighingOrderResponsibilityTest extends VeterinaryTestCase
{
    private Batch $batch;
    private Employee $anthony;
    private Employee $pedro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->batch = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Lote Pesaje Resp',
            'activity_id' => Activity::withoutGlobalScopes()->where('code', 'RECRIA')->firstOrFail()->id,
            'batch_type_id' => BatchType::withoutGlobalScopes()->where('code', 'GROWING_STEERS')->firstOrFail()->id,
            'is_active' => true,
        ]);

        for ($i = 1; $i <= 2; $i++) {
            Caravan::create([
                'company_id' => $this->company->id,
                'batch_id' => $this->batch->id,
                'identification' => "PS-RESP-{$i}",
                'sex' => 'M',
                'teeth' => 0,
            ]);
        }

        $this->anthony = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Anthony',
            'last_name' => 'Campo',
            'phone' => '+54 9 351 555-3333',
        ]);

        $this->pedro = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Pedro',
            'last_name' => 'Relevo',
            'phone' => '+54 9 351 555-4444',
        ]);

        DB::table('company_user')
            ->where('company_id', $this->company->id)
            ->where('user_id', $this->user->id)
            ->update(['employee_id' => null]);
    }

    public function test_register_batch_weighing_with_handover_and_expose_responsibility(): void
    {
        $response = $this->apiAs('POST', '/weighing-orders/register-batch', [
            'batch_id' => $this->batch->id,
            'weighing_type' => 'BATCH_CONTROL',
            'weighing_date' => now()->toDateString(),
            'entry' => 'LOADS',
            'employee_id' => $this->anthony->id,
            'completed_by_employee_id' => $this->pedro->id,
            'groups' => [
                ['head_count' => 2, 'gross_weight' => 860],
            ],
        ])->assertStatus(201);

        $response->assertJsonPath('status', 'EXECUTED')
            ->assertJsonPath('assignee.id', $this->anthony->id)
            ->assertJsonPath('assignee.name', 'Anthony Campo')
            ->assertJsonPath('completed_by.id', $this->pedro->id)
            ->assertJsonPath('completed_by.name', 'Pedro Relevo')
            ->assertJsonPath('can_share_whatsapp', false);

        $orderId = (int) $response->json('id');

        $this->apiAs('GET', "/weighing-orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('assignee.id', $this->anthony->id)
            ->assertJsonPath('completed_by.id', $this->pedro->id)
            ->assertJsonPath('can_share_whatsapp', false);

        $this->apiAs('GET', "/batches/{$this->batch->id}/weighing-orders")
            ->assertOk()
            ->assertJsonPath('0.assignee.id', $this->anthony->id)
            ->assertJsonPath('0.completed_by.id', $this->pedro->id);
    }

    public function test_register_batch_weighing_resolves_completed_by_from_user_or_assignee(): void
    {
        // Without linked user employee, falls back to assignee.
        $fallback = $this->apiAs('POST', '/weighing-orders/register-batch', [
            'batch_id' => $this->batch->id,
            'weighing_type' => 'BATCH_CONTROL',
            'weighing_date' => now()->toDateString(),
            'entry' => 'LOADS',
            'employee_id' => $this->anthony->id,
            'groups' => [
                ['head_count' => 2, 'gross_weight' => 840],
            ],
        ])->assertStatus(201);

        $fallback->assertJsonPath('assignee.id', $this->anthony->id)
            ->assertJsonPath('completed_by.id', $this->anthony->id);

        // When signed-in user is linked to Pedro, completion defaults to Pedro.
        DB::table('company_user')
            ->where('company_id', $this->company->id)
            ->where('user_id', $this->user->id)
            ->update(['employee_id' => $this->pedro->id]);

        $linked = $this->apiAs('POST', '/weighing-orders/register-batch', [
            'batch_id' => $this->batch->id,
            'weighing_type' => 'BATCH_CONTROL',
            'weighing_date' => now()->toDateString(),
            'entry' => 'LOADS',
            'employee_id' => $this->anthony->id,
            'groups' => [
                ['head_count' => 2, 'gross_weight' => 850],
            ],
        ])->assertStatus(201);

        $linked->assertJsonPath('assignee.id', $this->anthony->id)
            ->assertJsonPath('completed_by.id', $this->pedro->id);
    }

    public function test_reassign_and_clear_assignee_on_active_order_and_block_closed_orders(): void
    {
        $order = $this->createOrder('ISSUED', $this->anthony->id);

        $reassigned = $this->apiAs('PATCH', "/weighing-orders/{$order->id}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();

        $reassigned->assertJsonPath('assignee.id', $this->pedro->id)
            ->assertJsonPath('assignee.name', 'Pedro Relevo')
            ->assertJsonPath('responsable', 'Pedro Relevo');

        $cleared = $this->apiAs('PATCH', "/weighing-orders/{$order->id}/assignee", [
            'employee_id' => null,
        ])->assertOk();

        $cleared->assertJsonPath('assignee', null)
            ->assertJsonPath('responsable', null);

        $actions = collect($cleared->json('history'))
            ->map(fn (array $h) => $h['metadata']['action'] ?? null)
            ->filter()
            ->values()
            ->all();

        $this->assertSame(['assignee_changed', 'assignee_changed'], $actions);

        // Closed/executed orders reject reassignment.
        $closed = $this->createOrder('EXECUTED', $this->anthony->id);
        $this->apiAs('PATCH', "/weighing-orders/{$closed->id}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertStatus(422)->assertJsonPath('code', 'NOT_ASSIGNABLE');
    }

    public function test_whatsapp_share_only_allows_firm_open_orders_and_records_notification(): void
    {
        foreach (['DRAFT', 'EXECUTED', 'CLOSED_INCOMPLETE', 'CANCELLED'] as $blockedStatus) {
            $blocked = $this->createOrder($blockedStatus, $this->anthony->id);

            $this->apiAs('GET', "/weighing-orders/{$blocked->id}")
                ->assertOk()
                ->assertJsonPath('can_share_whatsapp', false);

            $this->apiAs('GET', "/weighing-orders/{$blocked->id}/whatsapp-share")
                ->assertStatus(422)
                ->assertJsonPath('code', 'ORDER_NOT_COMMUNICABLE');

            $this->apiAs('POST', "/weighing-orders/{$blocked->id}/whatsapp-notified", [
                'employee_id' => $this->anthony->id,
            ])->assertStatus(422)->assertJsonPath('code', 'ORDER_NOT_COMMUNICABLE');
        }

        // Issued order succeeds and builds the message + deep link.
        $issued = $this->createOrder('ISSUED', $this->anthony->id, 'Traer balanza portátil');

        $this->apiAs('GET', "/weighing-orders/{$issued->id}")
            ->assertOk()
            ->assertJsonPath('can_share_whatsapp', true);

        $share = $this->apiAs('GET', "/weighing-orders/{$issued->id}/whatsapp-share")->assertOk();
        $share->assertJsonPath('order_id', $issued->id)
            ->assertJsonPath('order_code', $issued->code)
            ->assertJsonPath('employee.id', $this->anthony->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515553333', (string) $share->json('whatsapp_url'));
        $this->assertStringContainsString('Lote Pesaje Resp', (string) $share->json('message'));
        $this->assertStringContainsString('Traer balanza portátil', (string) $share->json('message'));

        // Explicit recipient override works.
        $overrideShare = $this->apiAs('GET', "/weighing-orders/{$issued->id}/whatsapp-share?employee_id={$this->pedro->id}")
            ->assertOk();
        $overrideShare->assertJsonPath('employee.id', $this->pedro->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515554444', (string) $overrideShare->json('whatsapp_url'));

        // Logging the notification updates last_notified and appends history.
        $notified = $this->apiAs('POST', "/weighing-orders/{$issued->id}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertOk();

        $notified->assertJsonPath('last_notified.employee.id', $this->anthony->id)
            ->assertJsonPath('last_notified.employee.name', 'Anthony Campo');
        $this->assertNotNull($notified->json('last_notified.at'));

        $actions = collect($notified->json('history'))
            ->map(fn (array $h) => $h['metadata']['action'] ?? null)
            ->filter()
            ->values()
            ->all();
        $this->assertSame(['whatsapp_notified'], $actions);
    }

    public function test_foreign_company_employee_is_rejected(): void
    {
        $otherCompany = Company::create(['name' => 'Otra Empresa Pesaje']);
        $foreignEmployee = Employee::create([
            'company_id' => $otherCompany->id,
            'first_name' => 'Externo',
            'last_name' => 'Otro',
            'phone' => '+54 9 351 555-9999',
        ]);

        $order = $this->createOrder('ISSUED', null);

        $this->apiAs('PATCH', "/weighing-orders/{$order->id}/assignee", [
            'employee_id' => $foreignEmployee->id,
        ])->assertStatus(422)->assertJsonPath('code', 'EMPLOYEE_NOT_FOUND');

        $this->apiAs('POST', '/weighing-orders/register-batch', [
            'batch_id' => $this->batch->id,
            'weighing_type' => 'BATCH_CONTROL',
            'weighing_date' => now()->toDateString(),
            'entry' => 'LOADS',
            'employee_id' => $foreignEmployee->id,
            'groups' => [
                ['head_count' => 2, 'gross_weight' => 860],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'EMPLOYEE_NOT_FOUND');
    }

    private function createOrder(string $status, ?int $employeeId, ?string $observations = null): WeighingOrder
    {
        return WeighingOrder::create([
            'company_id' => $this->company->id,
            'code' => 'PS-' . now()->format('Ymd') . '-' . str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT),
            'status' => $status,
            'kind' => 'PLANNED',
            'mode' => 'INDIVIDUAL',
            'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::CONTROL),
            'batch_id' => $this->batch->id,
            'shrunk_condition' => 'FULL_WEIGHT',
            'weighing_date' => now()->toDateString(),
            'planned_head_count' => 2,
            'requested_by_user_id' => $this->user->id,
            'employee_id' => $employeeId,
            'observations' => $observations,
        ]);
    }
}
