<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

/**
 * End-to-end verification of staff responsibility, WhatsApp communication logging (blocking drafts
 * and closed orders), and zero-friction shift handover (`completed_by_employee_id`) on birth orders.
 */
final class BirthOrderResponsibilityTest extends BirthOrderTestCase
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
        $female = $this->pregnantFemale('BO-RESP-1');
        $created = $this->emit([$female], ['employee_id' => $this->anthony->id])->assertStatus(201);

        $created->assertJsonPath('assignee.id', $this->anthony->id);
        $created->assertJsonPath('assignee.name', 'Anthony Campo');
        $created->assertJsonPath('can_share_whatsapp', true);

        $list = $this->apiAs('GET', '/birth-orders')->assertOk()->json();
        $row = collect($list)->firstWhere('id', $created->json('id'));
        $this->assertSame($this->anthony->id, $row['assignee']['id']);
        $this->assertSame('Anthony Campo', $row['assignee']['name']);
        $this->assertTrue($row['can_share_whatsapp']);

        $withRoll = $this->apiAs('GET', '/birth-orders?with_roll=1')->assertOk()->json();
        $rollRow = collect($withRoll)->firstWhere('id', $created->json('id'));
        $this->assertSame($this->anthony->id, $rollRow['assignee']['id']);
    }

    public function test_update_draft_can_change_and_clear_assignee(): void
    {
        $female = $this->pregnantFemale('BO-RESP-UPD');
        $draft = $this->emit([$female], ['issue' => false, 'employee_id' => $this->anthony->id])->assertStatus(201);
        $orderId = (int) $draft->json('id');

        $updated = $this->apiAs('PUT', "/birth-orders/{$orderId}", [
            'period_start' => now()->toDateString(),
            'period_end' => now()->addDays(45)->toDateString(),
            'employee_id' => $this->pedro->id,
            'animals' => [['caravan_id' => $female->id]],
        ])->assertOk();

        $updated->assertJsonPath('assignee.id', $this->pedro->id);
        $updated->assertJsonPath('assignee.name', 'Pedro Relevo');

        $cleared = $this->apiAs('PUT', "/birth-orders/{$orderId}", [
            'period_start' => now()->toDateString(),
            'period_end' => now()->addDays(45)->toDateString(),
            'employee_id' => null,
            'animals' => [['caravan_id' => $female->id]],
        ])->assertOk();

        $cleared->assertJsonPath('assignee', null);
    }

    public function test_reassign_and_clear_assignee_record_history(): void
    {
        $orderId = (int) $this->emit([$this->pregnantFemale('BO-RESP-2')], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $reassigned = $this->apiAs('PATCH', "/birth-orders/{$orderId}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();

        $reassigned->assertJsonPath('assignee.id', $this->pedro->id);
        $reassigned->assertJsonPath('assignee.name', 'Pedro Relevo');

        $cleared = $this->apiAs('PATCH', "/birth-orders/{$orderId}/assignee", [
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
        $draft = $this->emit([$this->pregnantFemale('BO-RESP-3')], ['issue' => false, 'employee_id' => $this->anthony->id])
            ->assertStatus(201);
        $orderId = (int) $draft->json('id');

        $draft->assertJsonPath('status', 'DRAFT');
        $draft->assertJsonPath('can_share_whatsapp', false);

        // Drafts must not be communicated.
        $this->apiAs('GET', "/birth-orders/{$orderId}/whatsapp-share")->assertStatus(422);
        $this->apiAs('POST', "/birth-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertStatus(422);

        // Once issued, WhatsApp share and logging succeed.
        $this->apiAs('POST', "/birth-orders/{$orderId}/issue")->assertOk();

        $share = $this->apiAs('GET', "/birth-orders/{$orderId}/whatsapp-share")->assertOk();
        $share->assertJsonPath('employee.id', $this->anthony->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515553333', (string) $share->json('whatsapp_url'));
        $this->assertStringContainsString('Rodeo Cría A BO', (string) $share->json('message'));

        // Explicit recipient override works too.
        $overrideShare = $this->apiAs('GET', "/birth-orders/{$orderId}/whatsapp-share?employee_id={$this->pedro->id}")->assertOk();
        $overrideShare->assertJsonPath('employee.id', $this->pedro->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515554444', (string) $overrideShare->json('whatsapp_url'));

        $notified = $this->apiAs('POST', "/birth-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertOk();

        $notified->assertJsonPath('last_notified.employee.id', $this->anthony->id);
        $this->assertNotNull($notified->json('last_notified.at'));
        $this->assertContains(
            'whatsapp_notified',
            collect($notified->json('history'))->map(fn (array $h) => $h['metadata']['action'] ?? null)->all()
        );
    }

    public function test_shift_handover_records_completed_by_on_execution_only_when_closed(): void
    {
        $a = $this->pregnantFemale('BO-RESP-4A');
        $b = $this->pregnantFemale('BO-RESP-4B');
        $orderId = (int) $this->emit([$a, $b], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        // Round 1 leaves order PARTIAL: completed_by stays null and WhatsApp stays allowed.
        $this->apiAs('POST', "/birth-orders/{$orderId}/execute", [
            'completed_by_employee_id' => $this->pedro->id,
            'animals' => [
                [
                    'caravan_id' => $a->id,
                    'outcome' => 'LIVE',
                    'birth_date' => now()->toDateString(),
                    'calf_identification' => 'BO-RESP-C4A',
                    'calf_sex' => 'M',
                    'calf_weight' => 33.0,
                ],
            ],
        ])->assertStatus(201);

        $partial = $this->apiAs('GET', "/birth-orders/{$orderId}")->assertOk();
        $partial->assertJsonPath('status', 'PARTIAL');
        $partial->assertJsonPath('completed_by', null);
        $partial->assertJsonPath('can_share_whatsapp', true);

        // Round 2 closes the order as EXECUTED with Pedro as handover completer.
        $this->apiAs('POST', "/birth-orders/{$orderId}/execute", [
            'completed_by_employee_id' => $this->pedro->id,
            'animals' => [
                [
                    'caravan_id' => $b->id,
                    'outcome' => 'STILLBORN',
                    'birth_date' => now()->toDateString(),
                ],
            ],
        ])->assertStatus(201);

        $detail = $this->apiAs('GET', "/birth-orders/{$orderId}")->assertOk();
        $detail->assertJsonPath('status', 'EXECUTED');
        $detail->assertJsonPath('assignee.id', $this->anthony->id);
        $detail->assertJsonPath('completed_by.id', $this->pedro->id);
        $detail->assertJsonPath('completed_by.name', 'Pedro Relevo');
        $detail->assertJsonPath('can_share_whatsapp', false);

        // Closed orders cannot share via WhatsApp or reassign.
        $this->apiAs('GET', "/birth-orders/{$orderId}/whatsapp-share")->assertStatus(422);
        $this->apiAs('PATCH', "/birth-orders/{$orderId}/assignee", ['employee_id' => $this->pedro->id])->assertStatus(422);
    }

    public function test_close_incomplete_records_completed_by_and_blocks_whatsapp(): void
    {
        $a = $this->pregnantFemale('BO-RESP-5A');
        $b = $this->pregnantFemale('BO-RESP-5B');
        $orderId = (int) $this->emit([$a, $b], ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $this->apiAs('POST', "/birth-orders/{$orderId}/execute", [
            'animals' => [
                [
                    'caravan_id' => $a->id,
                    'outcome' => 'STILLBORN',
                    'birth_date' => now()->toDateString(),
                ],
            ],
        ])->assertStatus(201);

        $closed = $this->apiAs('POST', "/birth-orders/{$orderId}/close-incomplete", [
            'reason' => 'Fin de parición',
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertOk();

        $closed->assertJsonPath('status', 'CLOSED_INCOMPLETE');
        $closed->assertJsonPath('assignee.id', $this->anthony->id);
        $closed->assertJsonPath('completed_by.id', $this->pedro->id);
        $closed->assertJsonPath('can_share_whatsapp', false);

        $this->apiAs('GET', "/birth-orders/{$orderId}/whatsapp-share")->assertStatus(422);
    }

    public function test_register_births_persists_assignee_and_completed_by_when_closed(): void
    {
        $female = $this->pregnantFemale('BO-RESP-6');

        $registered = $this->apiAs('POST', '/birth-orders/register', [
            'period_start' => now()->toDateString(),
            'employee_id' => $this->anthony->id,
            'completed_by_employee_id' => $this->pedro->id,
            'animals' => [
                [
                    'caravan_id' => $female->id,
                    'outcome' => 'LIVE',
                    'birth_date' => now()->toDateString(),
                    'calf_identification' => 'BO-RESP-C6',
                    'calf_sex' => 'H',
                    'calf_weight' => 31.0,
                ],
            ],
        ])->assertStatus(201);

        $registered->assertJsonPath('order.status', 'EXECUTED');
        $registered->assertJsonPath('order.assignee.id', $this->anthony->id);
        $registered->assertJsonPath('order.completed_by.id', $this->pedro->id);
        $registered->assertJsonPath('order.can_share_whatsapp', false);
    }
}
