<?php

declare(strict_types=1);

namespace Tests\Feature\WeaningOrders;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

/**
 * End-to-end verification of staff responsibility, WhatsApp communication logging (blocking drafts
 * and closed orders), and zero-friction shift handover (`completed_by_employee_id`) on weaning orders.
 */
final class WeaningOrderResponsibilityTest extends WeaningOrderTestCase
{
    private Employee $anthony;
    private Employee $pedro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->anthony = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Anthony',
            'last_name' => 'Campo',
            'phone' => '+54 9 351 555-3333',
            'position' => 'Encargado',
            'is_active' => true,
        ]);

        $this->pedro = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Pedro',
            'last_name' => 'Relevo',
            'phone' => '+54 9 351 555-4444',
            'position' => 'Operario',
            'is_active' => true,
        ]);

        DB::table('company_user')
            ->where('company_id', $this->company->id)
            ->where('user_id', $this->user->id)
            ->update(['employee_id' => null]);
    }

    public function test_create_with_assignee_and_expose_in_list_and_detail(): void
    {
        $calf = $this->nursingCalf('WO-RESP-1', 'M');
        $created = $this->emitSingle([$calf], ['employee_id' => $this->anthony->id])->assertStatus(201);

        $created->assertJsonPath('assignee.id', $this->anthony->id);
        $created->assertJsonPath('assignee.name', 'Anthony Campo');
        $created->assertJsonPath('can_share_whatsapp', true);

        $list = $this->apiAs('GET', '/weaning-orders')->assertOk()->json();
        $row = collect($list)->firstWhere('id', $created->json('id'));
        $this->assertSame($this->anthony->id, $row['assignee']['id']);
        $this->assertSame('Anthony Campo', $row['assignee']['name']);
        $this->assertTrue($row['can_share_whatsapp']);
    }

    public function test_update_draft_can_change_and_clear_assignee(): void
    {
        $calf = $this->nursingCalf('WO-RESP-DRAFT', 'H');
        $draft = $this->emitSingle([$calf], ['issue' => false, 'employee_id' => $this->anthony->id])
            ->assertStatus(201);
        $orderId = $draft->json('id');

        $draft->assertJsonPath('assignee.id', $this->anthony->id);

        $updated = $this->apiAs('PUT', "/weaning-orders/{$orderId}", [
            'destination_mode' => 'single',
            'weaning_date' => now()->toDateString(),
            'weaning_type' => 'TRADITIONAL',
            'employee_id' => $this->pedro->id,
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]],
            'animals' => [['caravan_id' => $calf->id, 'destination_key' => 'd1']],
        ])->assertOk();

        $updated->assertJsonPath('assignee.id', $this->pedro->id);
        $updated->assertJsonPath('assignee.name', 'Pedro Relevo');
    }

    public function test_reassign_and_clear_assignee_record_history(): void
    {
        $orderId = $this->emitSingle([$this->nursingCalf('WO-RESP-2', 'M')], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $reassigned = $this->apiAs('PATCH', "/weaning-orders/{$orderId}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();

        $reassigned->assertJsonPath('assignee.id', $this->pedro->id);
        $reassigned->assertJsonPath('assignee.name', 'Pedro Relevo');

        $cleared = $this->apiAs('PATCH', "/weaning-orders/{$orderId}/assignee", [
            'employee_id' => null,
        ])->assertOk();

        $cleared->assertJsonPath('assignee', null);

        $actions = collect($cleared->json('history'))
            ->map(fn (array $h) => $h['metadata']['action'] ?? null)
            ->filter()
            ->values()
            ->all();

        $this->assertSame(['assignee_changed', 'assignee_changed'], $actions);
    }

    public function test_whatsapp_share_blocks_drafts_and_records_notification_when_issued(): void
    {
        $draft = $this->emitSingle([$this->nursingCalf('WO-RESP-3', 'H')], [
            'issue' => false,
            'employee_id' => $this->anthony->id,
        ])->assertStatus(201);
        $orderId = $draft->json('id');

        $draft->assertJsonPath('status', 'DRAFT');
        $draft->assertJsonPath('can_share_whatsapp', false);

        // Drafts must not be communicated.
        $this->apiAs('GET', "/weaning-orders/{$orderId}/whatsapp-share")->assertStatus(422);
        $this->apiAs('POST', "/weaning-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertStatus(422);

        // Once issued, WhatsApp share and logging succeed.
        $this->apiAs('POST', "/weaning-orders/{$orderId}/issue")->assertOk();

        $share = $this->apiAs('GET', "/weaning-orders/{$orderId}/whatsapp-share")->assertOk();
        $share->assertJsonPath('employee.id', $this->anthony->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515553333', (string) $share->json('whatsapp_url'));
        $this->assertStringContainsString('Destete Existente WO', (string) $share->json('message'));

        $notified = $this->apiAs('POST', "/weaning-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertOk();

        $notified->assertJsonPath('last_notified.employee.id', $this->anthony->id);
        $this->assertNotNull($notified->json('last_notified.at'));
    }

    public function test_shift_handover_records_completed_by_on_execution_and_blocks_whatsapp_after_close(): void
    {
        $calf = $this->nursingCalf('WO-RESP-4', 'M');
        $orderId = $this->emitSingle([$calf], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $this->apiAs('POST', "/weaning-orders/{$orderId}/execute", [
            'not_weighed_rest' => true,
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertStatus(201);

        $detail = $this->apiAs('GET', "/weaning-orders/{$orderId}")->assertOk();
        $detail->assertJsonPath('status', 'EXECUTED');
        $detail->assertJsonPath('assignee.id', $this->anthony->id);
        $detail->assertJsonPath('completed_by.id', $this->pedro->id);
        $detail->assertJsonPath('completed_by.name', 'Pedro Relevo');
        $detail->assertJsonPath('can_share_whatsapp', false);

        $this->apiAs('GET', "/weaning-orders/{$orderId}/whatsapp-share")->assertStatus(422);
    }

    public function test_close_incomplete_records_completed_by_employee(): void
    {
        $calfA = $this->nursingCalf('WO-RESP-5A', 'M');
        $calfB = $this->nursingCalf('WO-RESP-5B', 'H');
        $orderId = $this->emitSingle([$calfA, $calfB], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $this->apiAs('POST', "/weaning-orders/{$orderId}/execute", [
            'caravan_ids' => [$calfA->id],
            'not_weighed_rest' => true,
        ])->assertStatus(201);

        $closed = $this->apiAs('POST', "/weaning-orders/{$orderId}/close-incomplete", [
            'reason' => 'La otra cría quedó para la próxima manga',
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertOk();

        $closed->assertJsonPath('status', 'CLOSED_INCOMPLETE');
        $closed->assertJsonPath('assignee.id', $this->anthony->id);
        $closed->assertJsonPath('completed_by.id', $this->pedro->id);
        $closed->assertJsonPath('can_share_whatsapp', false);
    }

    public function test_register_weaning_records_assignee_and_completed_by(): void
    {
        $calf = $this->nursingCalf('WO-RESP-6', 'H');

        $response = $this->apiAs('POST', '/weaning-orders/register', [
            'destination_mode' => 'single',
            'weaning_date' => now()->toDateString(),
            'weaning_type' => 'TRADITIONAL',
            'employee_id' => $this->anthony->id,
            'completed_by_employee_id' => $this->pedro->id,
            'not_weighed_rest' => true,
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]],
            'animals' => [['caravan_id' => $calf->id, 'destination_key' => 'd1']],
        ])->assertStatus(201);

        $response->assertJsonPath('order.status', 'EXECUTED');
        $response->assertJsonPath('order.assignee.id', $this->anthony->id);
        $response->assertJsonPath('order.completed_by.id', $this->pedro->id);
        $response->assertJsonPath('order.can_share_whatsapp', false);
    }
}
