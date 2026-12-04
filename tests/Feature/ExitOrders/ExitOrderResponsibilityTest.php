<?php

declare(strict_types=1);

namespace Tests\Feature\ExitOrders;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

/**
 * End-to-end verification of staff responsibility, WhatsApp communication logging, and zero-friction
 * shift handover (`completed_by_employee_id`) on exit orders.
 */
final class ExitOrderResponsibilityTest extends ExitOrderTestCase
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
            'phone' => '+54 9 351 555-1111',
            'position' => 'Encargado',
            'is_active' => true,
        ]);

        $this->pedro = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Pedro',
            'last_name' => 'Relevo',
            'phone' => '+54 9 351 555-2222',
            'position' => 'Operario',
            'is_active' => true,
        ]);

        DB::table('company_user')
            ->where('company_id', $this->company->id)
            ->where('user_id', $this->user->id)
            ->update(['employee_id' => null]);
    }

    public function test_issue_with_and_without_assignee_exposes_assignee_in_list_and_detail(): void
    {
        $a1 = $this->steer('EX-R1');
        $a2 = $this->steer('EX-R2');

        $assigned = $this->issue([$a1], ['employee_id' => $this->anthony->id])->assertStatus(201);
        $assigned->assertJsonPath('assignee.id', $this->anthony->id);
        $assigned->assertJsonPath('assignee.name', 'Anthony Campo');
        $assigned->assertJsonPath('can_share_whatsapp', true);

        $unassigned = $this->issue([$a2])->assertStatus(201);
        $unassigned->assertJsonPath('assignee', null);

        $list = $this->apiAs('GET', '/exit-orders')->assertOk()->json();
        $row = collect($list)->firstWhere('id', $assigned->json('id'));
        $this->assertSame($this->anthony->id, $row['assignee']['id']);
        $this->assertSame('Anthony Campo', $row['assignee']['name']);
    }

    public function test_reassign_and_clear_assignee_record_history(): void
    {
        $orderId = $this->issue([$this->steer('EX-R3')], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $reassigned = $this->apiAs('PATCH', "/exit-orders/{$orderId}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();

        $reassigned->assertJsonPath('assignee.id', $this->pedro->id);
        $reassigned->assertJsonPath('assignee.name', 'Pedro Relevo');

        $cleared = $this->apiAs('PATCH', "/exit-orders/{$orderId}/assignee", [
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

    public function test_whatsapp_share_and_notification_recording_block_closed_orders(): void
    {
        $steer = $this->steer('EX-R4');
        $orderId = $this->issue([$steer], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $share = $this->apiAs('GET', "/exit-orders/{$orderId}/whatsapp-share")->assertOk();
        $share->assertJsonPath('employee.id', $this->anthony->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515551111', (string) $share->json('whatsapp_url'));
        $this->assertStringContainsString('Frigorífico de Prueba', (string) $share->json('message'));

        $notified = $this->apiAs('POST', "/exit-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertOk();

        $notified->assertJsonPath('last_notified.employee.id', $this->anthony->id);
        $this->assertNotNull($notified->json('last_notified.at'));

        // Execute and close the order: WhatsApp share must now be blocked.
        $this->execute($orderId, [$this->line($steer, ['weight_kg' => 420])])->assertOk();

        $this->apiAs('GET', "/exit-orders/{$orderId}/whatsapp-share")->assertStatus(422);
    }

    public function test_shift_handover_records_completed_by_on_execution_and_close_incomplete(): void
    {
        // Case 1: full execution with explicit handover to Pedro.
        $steer1 = $this->steer('EX-R5');
        $order1 = $this->issue([$steer1], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $done = $this->execute($order1, [$this->line($steer1, ['weight_kg' => 410])], [
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertOk();

        $done->assertJsonPath('status', 'EXECUTED');
        $done->assertJsonPath('assignee.id', $this->anthony->id);
        $done->assertJsonPath('completed_by.id', $this->pedro->id);
        $done->assertJsonPath('completed_by.name', 'Pedro Relevo');
        $done->assertJsonPath('can_share_whatsapp', false);

        // Case 2: partial execution followed by close-incomplete with fallback to assigned employee.
        $steer2 = $this->steer('EX-R6');
        $steer3 = $this->steer('EX-R7');
        $order2 = $this->issue([$steer2, $steer3], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $partial = $this->execute($order2, [$this->line($steer2, ['weight_kg' => 400])])->assertOk();
        $partial->assertJsonPath('status', 'PARTIAL');
        $partial->assertJsonPath('completed_by', null);

        $closed = $this->apiAs('POST', "/exit-orders/{$order2}/close", [
            'reason' => 'Quedó uno sin subir al camión',
        ])->assertOk();

        $closed->assertJsonPath('status', 'CLOSED_INCOMPLETE');
        $closed->assertJsonPath('completed_by.id', $this->anthony->id);
    }
}
