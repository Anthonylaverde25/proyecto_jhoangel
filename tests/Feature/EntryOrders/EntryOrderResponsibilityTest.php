<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

final class EntryOrderResponsibilityTest extends EntryOrderTestCase
{
    private Employee $anthony;
    private Employee $pedro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->anthony = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Anthony',
            'last_name' => 'Laverde',
            'phone' => '+54 9 379 411-2233',
        ]);

        $this->pedro = Employee::create([
            'company_id' => $this->company->id,
            'first_name' => 'Pedro',
            'last_name' => 'Gómez',
            'phone' => '+54 9 379 455-6677',
        ]);
    }

    public function test_me_exposes_linked_employee_id_for_active_company(): void
    {
        DB::table('company_user')
            ->where('user_id', $this->user->id)
            ->where('company_id', $this->company->id)
            ->update(['employee_id' => null]);

        $before = $this->apiAs('GET', '/me')->assertOk();
        $companyBefore = collect($before->json('companies'))->firstWhere('id', $this->company->id);
        $this->assertNull($companyBefore['employee_id']);

        DB::table('company_user')
            ->where('user_id', $this->user->id)
            ->where('company_id', $this->company->id)
            ->update(['employee_id' => $this->anthony->id]);

        $after = $this->apiAs('GET', '/me')->assertOk();
        $companyAfter = collect($after->json('companies'))->firstWhere('id', $this->company->id);
        $this->assertSame($this->anthony->id, $companyAfter['employee_id']);
    }

    public function test_create_with_assignee_and_without_assignee(): void
    {
        $assigned = $this->createOrder([
            'employee_id' => $this->anthony->id,
            'responsable' => null,
        ])->assertCreated();

        $this->assertSame($this->anthony->id, $assigned->json('order.assignee.id'));
        $this->assertSame('Anthony Laverde', $assigned->json('order.assignee.name'));
        $this->assertSame('Anthony Laverde', $assigned->json('order.responsable'));
        $this->assertTrue($assigned->json('order.can_share_whatsapp'));

        $unassigned = $this->createOrder([
            'employee_id' => null,
            'responsable' => null,
        ])->assertCreated();

        $this->assertNull($unassigned->json('order.assignee'));
        $this->assertNull($unassigned->json('order.responsable'));
    }

    public function test_reassign_and_clear_assignee_record_history(): void
    {
        $order = $this->createOrder(['employee_id' => $this->anthony->id, 'responsable' => null])
            ->assertCreated()
            ->json('order');

        $reassigned = $this->apiAs('PATCH', "/entry-orders/{$order['id']}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();

        $this->assertSame($this->pedro->id, $reassigned->json('assignee.id'));
        $this->assertSame('Pedro Gómez', $reassigned->json('assignee.name'));
        $this->assertSame('Pedro Gómez', $reassigned->json('responsable'));

        $historyActions = collect($reassigned->json('history'))->pluck('metadata.action')->filter()->values()->all();
        $this->assertContains('assignee_changed', $historyActions);

        $cleared = $this->apiAs('PATCH', "/entry-orders/{$order['id']}/assignee", [
            'employee_id' => null,
        ])->assertOk();

        $this->assertNull($cleared->json('assignee'));
        $this->assertNull($cleared->json('responsable'));
    }

    public function test_whatsapp_share_blocks_drafts_and_records_notification_on_confirmed_orders(): void
    {
        $draft = $this->createOrder(['employee_id' => $this->anthony->id], confirm: false)
            ->assertCreated()
            ->json('order');

        $this->assertFalse($draft['can_share_whatsapp']);

        $this->apiAs('GET', "/entry-orders/{$draft['id']}/whatsapp-share")
            ->assertStatus(422)
            ->assertJsonPath('code', 'ORDER_NOT_COMMUNICABLE');

        $this->apiAs('POST', "/entry-orders/{$draft['id']}/confirm")->assertOk();

        // Uses assigned employee automatically when employee_id is omitted
        $share = $this->apiAs('GET', "/entry-orders/{$draft['id']}/whatsapp-share")->assertOk();
        $this->assertSame($this->anthony->id, $share->json('employee.id'));
        $this->assertStringContainsString('5493794112233', (string) $share->json('whatsapp_url'));
        $this->assertStringContainsString($draft['code'], (string) $share->json('message'));

        // Record that WhatsApp was sent
        $notified = $this->apiAs('POST', "/entry-orders/{$draft['id']}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertOk();

        $this->assertSame($this->anthony->id, $notified->json('last_notified.employee.id'));
        $this->assertNotNull($notified->json('last_notified.at'));
        $this->assertContains(
            'whatsapp_notified',
            collect($notified->json('history'))->pluck('metadata.action')->filter()->values()->all()
        );
    }

    public function test_shift_handover_records_completed_by_employee_on_final_reception_and_close_incomplete(): void
    {
        $order = $this->createOrder([
            'head_count' => 2,
            'sex_composition' => 'MALE',
            'male_count' => null,
            'female_count' => null,
            'employee_id' => $this->anthony->id,
        ])->assertCreated()->json('order');

        $withDte = $this->loadDte($order['id'], 2);
        $dteId = $withDte['dtes'][0]['id'];

        $received = $this->apiAs('POST', "/entry-orders/{$order['id']}/receive", [
            'method' => 'MANUAL',
            'received_at' => now()->toDateString(),
            'dte_id' => $dteId,
            'completed_by_employee_id' => $this->pedro->id,
            'animals' => [
                ['caravana' => 'RESP-001', 'sex' => 'M', 'breed_position' => 1, 'category_position' => 1, 'weight' => 180],
                ['caravana' => 'RESP-002', 'sex' => 'M', 'breed_position' => 1, 'category_position' => 1, 'weight' => 185],
            ],
        ])->assertOk();

        $this->assertSame('COMPLETED', $received->json('order.status'));
        $this->assertSame($this->anthony->id, $received->json('order.assignee.id'));
        $this->assertSame($this->pedro->id, $received->json('order.completed_by.id'));
        $this->assertFalse($received->json('order.can_share_whatsapp'));

        // Auto-resolution on close-incomplete: resolves linked user's employee_id automatically
        DB::table('company_user')
            ->where('user_id', $this->user->id)
            ->where('company_id', $this->company->id)
            ->update(['employee_id' => $this->pedro->id]);

        $order2 = $this->createOrder([
            'head_count' => 4,
            'sex_composition' => 'MALE',
            'male_count' => null,
            'female_count' => null,
            'employee_id' => $this->anthony->id,
        ])->assertCreated()->json('order');
        $this->loadDte($order2['id'], 4);

        $closed = $this->apiAs('POST', "/entry-orders/{$order2['id']}/close-incomplete", [
            'reason' => 'No llegará el resto del lote',
        ])->assertOk();

        $this->assertSame('CLOSED_INCOMPLETE', $closed->json('status'));
        $this->assertSame($this->anthony->id, $closed->json('assignee.id'));
        $this->assertSame($this->pedro->id, $closed->json('completed_by.id'));
    }
}
