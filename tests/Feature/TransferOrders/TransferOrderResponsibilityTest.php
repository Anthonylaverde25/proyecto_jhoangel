<?php

declare(strict_types=1);

namespace Tests\Feature\TransferOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * End-to-end verification of staff responsibility, WhatsApp communication logging (blocking drafts),
 * and zero-friction shift handover (`completed_by_employee_id`) on transfer orders.
 */
final class TransferOrderResponsibilityTest extends VeterinaryTestCase
{
    private Batch $source;
    private Batch $target;
    private Employee $anthony;
    private Employee $pedro;

    protected function setUp(): void
    {
        parent::setUp();

        $operationalTypeId = (int) BatchType::withoutGlobalScopes()->where('code', 'OPERATIONAL')->value('id');

        $this->source = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Cría Origen TR Resp',
            'activity_id' => $this->activityId('CRIA'),
            'is_active' => true,
        ]);

        $this->target = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Recría Destino TR Resp',
            'activity_id' => $this->activityId('RECRIA'),
            'batch_type_id' => $operationalTypeId,
            'is_active' => true,
        ]);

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
        $animal = $this->animal('TR-RESP-1');
        $created = $this->createOrder([$animal], true, ['employee_id' => $this->anthony->id])->assertStatus(201);

        $created->assertJsonPath('assignee.id', $this->anthony->id);
        $created->assertJsonPath('assignee.name', 'Anthony Campo');
        $created->assertJsonPath('can_share_whatsapp', true);

        $list = $this->apiAs('GET', '/transfer-orders')->assertOk()->json();
        $row = collect($list)->firstWhere('id', $created->json('id'));
        $this->assertSame($this->anthony->id, $row['assignee']['id']);
        $this->assertSame('Anthony Campo', $row['assignee']['name']);
    }

    public function test_reassign_and_clear_assignee_record_history(): void
    {
        $orderId = $this->createOrder([$this->animal('TR-RESP-2')], true, ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $reassigned = $this->apiAs('PATCH', "/transfer-orders/{$orderId}/assignee", [
            'employee_id' => $this->pedro->id,
        ])->assertOk();

        $reassigned->assertJsonPath('assignee.id', $this->pedro->id);
        $reassigned->assertJsonPath('assignee.name', 'Pedro Relevo');

        $cleared = $this->apiAs('PATCH', "/transfer-orders/{$orderId}/assignee", [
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
        $draft = $this->createOrder([$this->animal('TR-RESP-3')], false, ['employee_id' => $this->anthony->id])
            ->assertStatus(201);
        $orderId = $draft->json('id');

        $draft->assertJsonPath('status', 'DRAFT');
        $draft->assertJsonPath('can_share_whatsapp', false);

        // Drafts must not be communicated.
        $this->apiAs('GET', "/transfer-orders/{$orderId}/whatsapp-share")->assertStatus(422);
        $this->apiAs('POST', "/transfer-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertStatus(422);

        // Once issued, WhatsApp share and logging succeed.
        $this->apiAs('POST', "/transfer-orders/{$orderId}/issue")->assertOk();

        $share = $this->apiAs('GET', "/transfer-orders/{$orderId}/whatsapp-share")->assertOk();
        $share->assertJsonPath('employee.id', $this->anthony->id);
        $this->assertStringContainsString('api.whatsapp.com/send?phone=5493515553333', (string) $share->json('whatsapp_url'));
        $this->assertStringContainsString('Cría Origen TR Resp', (string) $share->json('message'));

        $notified = $this->apiAs('POST', "/transfer-orders/{$orderId}/whatsapp-notified", [
            'employee_id' => $this->anthony->id,
        ])->assertOk();

        $notified->assertJsonPath('last_notified.employee.id', $this->anthony->id);
        $this->assertNotNull($notified->json('last_notified.at'));
    }

    public function test_shift_handover_records_completed_by_on_execution(): void
    {
        $orderId = $this->createOrder([$this->animal('TR-RESP-4')], true, ['employee_id' => $this->anthony->id])
            ->assertStatus(201)
            ->json('id');

        $this->apiAs('POST', "/transfer-orders/{$orderId}/execute", [
            'completed_by_employee_id' => $this->pedro->id,
        ])->assertStatus(201);

        $detail = $this->apiAs('GET', "/transfer-orders/{$orderId}")->assertOk();
        $detail->assertJsonPath('status', 'EXECUTED');
        $detail->assertJsonPath('assignee.id', $this->anthony->id);
        $detail->assertJsonPath('completed_by.id', $this->pedro->id);
        $detail->assertJsonPath('completed_by.name', 'Pedro Relevo');
        $detail->assertJsonPath('can_share_whatsapp', false);
    }

    private function animal(string $tag): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->source->id,
            'identification' => $tag,
            'sex' => 'M',
        ]);
    }

    /**
     * @param Caravan[] $animals
     * @param array<string, mixed> $overrides
     */
    private function createOrder(array $animals, bool $issue, array $overrides = []): TestResponse
    {
        return $this->apiAs('POST', '/transfer-orders', $overrides + [
            'source_batch_id' => $this->source->id,
            'destination_activity_id' => $this->activityId('RECRIA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'issue' => $issue,
            'destinations' => [
                [
                    'key' => 'd1',
                    'label' => $this->target->name,
                    'target_batch_id' => $this->target->id,
                ],
            ],
            'animals' => array_map(
                fn (Caravan $a) => ['caravan_id' => $a->id, 'destination_key' => 'd1'],
                $animals
            ),
        ]);
    }

    private function activityId(string $code): int
    {
        return (int) Activity::withoutGlobalScopes()->where('code', $code)->value('id');
    }
}
