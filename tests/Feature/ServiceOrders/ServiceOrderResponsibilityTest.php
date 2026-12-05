<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\Company;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * End-to-end verification of staff responsibility, WhatsApp communication logging (blocking
 * non-firm/closed states), and zero-friction shift handover (`completed_by_employee_id`) on
 * service orders.
 */
final class ServiceOrderResponsibilityTest extends VeterinaryTestCase
{
    private Batch $rodeo;
    private Batch $bullPaddock;
    private Employee $anthony;
    private Employee $pedro;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);

        $this->rodeo = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Rodeo Cría SO Resp',
            'is_active' => true,
            'activity_id' => $cria->id,
        ]);

        $this->bullPaddock = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Torada Descanso SO Resp',
            'is_active' => true,
            'activity_id' => $cria->id,
        ]);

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

    public function test_issue_with_assignee_exposes_responsibility_in_detail_and_list(): void
    {
        $this->cow('SO-RESP-01');
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004');

        $issued = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => now()->subDays(10)->toDateString(),
            'employee_id' => $this->anthony->id,
            'lots' => [[
                'batch_id' => $this->rodeo->id,
                'male_caravan_ids' => [$bull->id],
                'service_type' => 'single',
            ]],
        ])->assertStatus(201);

        $orderId = $issued->json('orders.0.id');
        $issued->assertJsonPath('orders.0.assignee.id', $this->anthony->id);
        $issued->assertJsonPath('orders.0.assignee.name', 'Anthony Campo');
        $issued->assertJsonPath('orders.0.can_share_whatsapp', true);

        $list = $this->apiAs('GET', '/service-orders')->assertOk()->json();
        $row = collect($list)->firstWhere('id', $orderId);
        $this->assertSame($this->anthony->id, $row['assignee']['id']);
        $this->assertSame('Anthony Campo', $row['assignee']['name']);
        $this->assertTrue($row['can_share_whatsapp']);
    }

    public function test_reassign_and_clear_assignee_record_history_and_reject_foreign_employee(): void
    {
        $this->cow('SO-RESP-02');
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004');

        $orderId = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => now()->subDays(5)->toDateString(),
            'employee_id' => $this->anthony->id,
            'lots' => [[
                'batch_id' => $this->rodeo->id,
                'male_caravan_ids' => [$bull->id],
                'service_type' => 'single',
            ]],
        ])->assertStatus(201)->json('orders.0.id');

        $otherCompany = Company::create(['name' => 'Otra Estancia SO', 'cuit' => '30-71999999-9']);
        $foreignEmployee = Employee::create([
            'company_id' => $otherCompany->id,
            'first_name' => 'Ajeno',
            'last_name' => 'Campo',
            'phone' => '+54 9 11 2222-3333',
        ]);

        $this->apiAs('PATCH', "/service-orders/{$orderId}/assignee", [
            'employee_id' => $foreignEmployee->id,
        ])->assertStatus(422);

        $reassigned = $this->apiAs('PATCH', "/service-orders/{$orderId}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();

        $reassigned->assertJsonPath('assignee.id', $this->pedro->id);
        $reassigned->assertJsonPath('assignee.name', 'Pedro Relevo');

        $cleared = $this->apiAs('PATCH', "/service-orders/{$orderId}/assignee", [
            'employee_id' => null,
        ])->assertOk();

        $cleared->assertJsonPath('assignee', null);

        $actions = collect($cleared->json('history'))
            ->map(fn (array $h) => $h['action_metadata']['action'] ?? null)
            ->filter()
            ->values()
            ->all();

        $this->assertSame(['assignee_changed', 'assignee_changed'], $actions);
    }

    public function test_planned_order_updates_assignee_blocks_whatsapp_until_started_and_logs_notification(): void
    {
        $this->cow('SO-RESP-03');
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004');

        $future = now()->addDays(10)->toDateString();
        $planned = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => $future,
            'employee_id' => $this->anthony->id,
            'lots' => [[
                'batch_id' => $this->rodeo->id,
                'male_caravan_ids' => [$bull->id],
                'service_type' => 'single',
            ]],
        ])->assertStatus(201);

        $orderId = $planned->json('orders.0.id');
        $planned->assertJsonPath('orders.0.status', 'PLANNED');
        $planned->assertJsonPath('orders.0.can_share_whatsapp', false);
        $planned->assertJsonPath('orders.0.assignee.id', $this->anthony->id);

        // Planned orders cannot be communicated via WhatsApp.
        $this->apiAs('GET', "/service-orders/{$orderId}/whatsapp-share")->assertStatus(422);
        $this->apiAs('POST', "/service-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertStatus(422);

        // Update planned order assignee.
        $updated = $this->apiAs('PATCH', "/service-orders/{$orderId}/planned", [
            'start_date' => $future,
            'male_caravan_ids' => [$bull->id],
            'employee_id' => $this->pedro->id,
        ])->assertOk();
        $updated->assertJsonPath('order.assignee.id', $this->pedro->id);

        // Start planned order: preserves assignee and becomes communicable.
        $started = $this->apiAs('POST', "/service-orders/{$orderId}/start", [
            'start_date' => now()->toDateString(),
        ])->assertOk();
        $started->assertJsonPath('order.status', 'APPROVED');
        $started->assertJsonPath('order.assignee.id', $this->pedro->id);
        $started->assertJsonPath('order.can_share_whatsapp', true);

        // Omitting ?employee_id= defaults to the order's assignee.
        $share = $this->apiAs('GET', "/service-orders/{$orderId}/whatsapp-share")->assertOk();
        $share->assertJsonPath('employee.id', $this->pedro->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515554444', (string) $share->json('whatsapp_url'));

        // Recording notification updates last_notified and history.
        $notified = $this->apiAs('POST', "/service-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();
        $notified->assertJsonPath('last_notified.employee.id', $this->pedro->id);
        $notified->assertJsonPath('last_notified.employee.name', 'Pedro Relevo');
        $this->assertNotNull($notified->json('last_notified.at'));
        $this->assertContains(
            'whatsapp_notified',
            collect($notified->json('history'))->map(fn (array $h) => $h['action_metadata']['action'] ?? null)->all()
        );
    }

    public function test_draft_order_blocks_whatsapp_and_accepts_assignee(): void
    {
        $cow = $this->cow('SO-RESP-04');
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004');

        $draft = $this->apiAs('POST', '/service-orders', [
            'batch_id' => $this->rodeo->id,
            'planned_start_date' => now()->toDateString(),
            'male_caravan_ids' => [$bull->id],
            'female_caravan_ids' => [$cow->id],
            'employee_id' => $this->anthony->id,
        ])->assertStatus(201);

        $orderId = $draft->json('id');
        $draft->assertJsonPath('status', 'DRAFT');
        $draft->assertJsonPath('assignee.id', $this->anthony->id);
        $draft->assertJsonPath('can_share_whatsapp', false);

        $this->apiAs('GET', "/service-orders/{$orderId}/whatsapp-share")->assertStatus(422);
        $this->apiAs('POST', "/service-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertStatus(422);
    }

    public function test_shift_handover_records_completed_by_on_close_service_and_close_diagnosis_and_blocks_closed_whatsapp(): void
    {
        $cow = $this->cow('SO-RESP-05');
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004');

        $orderId = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => now()->subDays(90)->toDateString(),
            'employee_id' => $this->anthony->id,
            'lots' => [[
                'batch_id' => $this->rodeo->id,
                'male_caravan_ids' => [$bull->id],
                'service_type' => 'single',
            ]],
        ])->assertStatus(201)->json('orders.0.id');

        // 1. Bull withdrawal (close-service) with handover to Pedro.
        $withdrawn = $this->apiAs('POST', "/service-orders/{$orderId}/close-service", [
            'withdrawal_date' => now()->subDays(50)->toDateString(),
            'default_destination_batch_id' => $this->bullPaddock->id,
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertOk();

        $withdrawn->assertJsonPath('order.status', 'BULLS_WITHDRAWN');
        $withdrawn->assertJsonPath('order.assignee.id', $this->anthony->id);
        $withdrawn->assertJsonPath('order.completed_by.id', $this->pedro->id);
        $withdrawn->assertJsonPath('order.completed_by.name', 'Pedro Relevo');
        $withdrawn->assertJsonPath('order.can_share_whatsapp', true);

        // 2. Final diagnosis closure (close-diagnosis) preserves completed_by if omitted or overrides when given.
        $closed = $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->toDateString(),
            'diagnoses' => [[
                'caravan_id' => $cow->id,
                'is_pregnant' => true,
                'gestation_months' => 2.5,
            ]],
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertOk();

        $closed->assertJsonPath('order.status', 'SUCCESS');
        $closed->assertJsonPath('order.completed_by.id', $this->pedro->id);
        $closed->assertJsonPath('order.can_share_whatsapp', false);

        // Closed orders reject WhatsApp share, notification, and reassignment.
        $this->apiAs('GET', "/service-orders/{$orderId}/whatsapp-share")->assertStatus(422);
        $this->apiAs('POST', "/service-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertStatus(422);
        $this->apiAs('PATCH', "/service-orders/{$orderId}/assignee", [
            'employee_id' => $this->anthony->id,
        ])->assertStatus(422);
    }

    public function test_end_service_and_register_record_assignee_and_completed_by(): void
    {
        $cowA = $this->cow('SO-RESP-06');
        $aiOrderId = $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'AI',
            'start_date' => now()->subDays(10)->toDateString(),
            'employee_id' => $this->anthony->id,
            'lots' => [[
                'batch_id' => $this->rodeo->id,
                'selected_female_caravan_ids' => [$cowA->id],
                'male_caravan_ids' => [],
                'service_type' => 'single',
            ]],
        ])->assertStatus(201)->json('orders.0.id');

        $ended = $this->apiAs('POST', "/service-orders/{$aiOrderId}/end-service", [
            'end_date' => now()->toDateString(),
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertOk();

        $ended->assertJsonPath('status', 'SERVICE_ENDED');
        $ended->assertJsonPath('assignee.id', $this->anthony->id);
        $ended->assertJsonPath('completed_by.id', $this->pedro->id);

        // Register a past AI service with assignee and completed_by.
        $cowB = $this->cow('SO-RESP-07');
        $registered = $this->apiAs('POST', '/service-orders/register', [
            'service_method' => 'AI',
            'start_date' => now()->subDays(80)->toDateString(),
            'end_date' => now()->subDays(60)->toDateString(),
            'employee_id' => $this->anthony->id,
            'completed_by_employee_id' => $this->pedro->id,
            'lots' => [[
                'batch_id' => $this->rodeo->id,
                'female_caravan_ids' => [$cowB->id],
                'bulls' => [],
            ]],
        ])->assertStatus(201);

        $registered->assertJsonPath('orders.0.assignee.id', $this->anthony->id);
        $registered->assertJsonPath('orders.0.completed_by.id', $this->pedro->id);
    }

    private function cow(string $tag): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->rodeo->id,
            'identification' => $tag,
            'sex' => 'H',
            'teeth' => 4,
        ]);
    }

    private function bullIn(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $tag)
            ->firstOrFail();
        $bull->update(['batch_id' => $this->bullPaddock->id]);

        return $bull;
    }
}
