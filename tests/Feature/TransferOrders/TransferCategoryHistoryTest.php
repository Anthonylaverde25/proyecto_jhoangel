<?php

declare(strict_types=1);

namespace Tests\Feature\TransferOrders;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanCategoryChange;
use App\Models\TransferOrder;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * A transfer that changes an animal's category leaves the change in its category history
 * (caravan_category_changes), pointing at the transfer order, like every other change does.
 */
class TransferCategoryHistoryTest extends VeterinaryTestCase
{
    private Batch $source;
    private Batch $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Cría Origen HIST',
            'activity_id' => $this->activityId('CRIA'),
            'is_active' => true,
        ]);

        $this->target = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Invernada Destino HIST',
            'activity_id' => $this->activityId('INVERNADA'),
            'batch_type_id' => (int) BatchType::withoutGlobalScopes()->where('code', 'OPERATIONAL')->value('id'),
            'is_confined' => false,
            'is_active' => true,
        ]);
    }

    public function test_a_registered_transfer_records_the_change_against_its_order(): void
    {
        $vaquillona = $this->categoryId('VAQUILLONA');
        $reposicion = $this->subcategoryId('VAQUILLONA', 'REPOSICION');
        $faena = $this->subcategoryId('VAQUILLONA', 'DESCARTE_FAENA');
        $heifer = $this->animal('HIST-R1', 'H', $vaquillona, $reposicion);

        $response = $this->register([
            ['caravan_id' => $heifer->id, 'destination_key' => 'dest', 'category_id' => $vaquillona, 'subcategory_id' => $faena],
        ]);

        $response->assertStatus(201);
        $order = TransferOrder::findOrFail($response->json('order.id'));

        $changes = CaravanCategoryChange::where('caravan_id', $heifer->id)->get();
        $this->assertCount(1, $changes);
        $change = $changes->first();
        $this->assertSame($vaquillona, (int) $change->from_category_id);
        $this->assertSame($reposicion, (int) $change->from_subcategory_id);
        $this->assertSame($vaquillona, (int) $change->to_category_id);
        $this->assertSame($faena, (int) $change->to_subcategory_id);
        $this->assertSame('MANAGEMENT_DECISION', $change->cause);
        $this->assertSame('TRANSFER_ORDER', $change->source_type);
        $this->assertSame($order->id, (int) $change->source_id);
        $this->assertSame(now()->toDateString(), substr((string) $change->occurred_on, 0, 10));
        $this->assertSame("{$order->code} · Invernada Destino HIST", $change->notes);

        $this->assertSame($faena, (int) $heifer->fresh()->subcategory_id);
        $this->assertSame($this->target->id, (int) $heifer->fresh()->batch_id);
    }

    public function test_a_transfer_that_keeps_the_category_records_nothing(): void
    {
        // Not a replacement heifer: one would lose the subcategory in Invernada (ReplacementToFatteningTest).
        $heifer = $this->animal('HIST-R2', 'H', $this->categoryId('VAQUILLONA'), $this->subcategoryId('VAQUILLONA', 'DESCARTE_FAENA'));

        $this->register([['caravan_id' => $heifer->id, 'destination_key' => 'dest']])->assertStatus(201);

        $this->assertSame(0, CaravanCategoryChange::where('caravan_id', $heifer->id)->count());
    }

    public function test_the_dentition_read_with_the_change_is_kept(): void
    {
        $calf = $this->animal('HIST-R3', 'H', $this->categoryId('TERNERO'));

        $this->register([[
            'caravan_id' => $calf->id,
            'destination_key' => 'dest',
            'teeth' => '2D',
            'category_id' => $this->categoryId('VAQUILLONA'),
        ]])->assertStatus(201);

        $calf = $calf->fresh();
        $this->assertSame(2, (int) $calf->teeth);
        $this->assertSame($this->categoryId('VAQUILLONA'), (int) $calf->category_id);
        $this->assertSame($this->target->id, (int) $calf->batch_id);
        $this->assertSame(1, CaravanCategoryChange::where('caravan_id', $calf->id)->count());
    }

    public function test_going_back_in_age_is_refused_and_nothing_moves(): void
    {
        $steer = $this->animal('HIST-R4', 'M', $this->categoryId('NOVILLO'));

        $response = $this->register([
            ['caravan_id' => $steer->id, 'destination_key' => 'dest', 'category_id' => $this->categoryId('TERNERO')],
        ]);

        $response->assertStatus(422);
        $this->assertSame('FORBIDDEN_CATEGORY', $response->json('row_errors.0.errors.0.code'));
        $this->assertStringContainsString('Corrección de carga', $response->json('row_errors.0.errors.0.message'));
        $this->assertSame($this->source->id, (int) $steer->fresh()->batch_id);
        $this->assertSame($this->categoryId('NOVILLO'), (int) $steer->fresh()->category_id);
        $this->assertSame(0, CaravanCategoryChange::where('caravan_id', $steer->id)->count());
    }

    public function test_a_movement_dated_before_a_later_change_is_refused(): void
    {
        $calf = $this->animal('HIST-R5', 'H', $this->categoryId('TERNERO'));
        CaravanCategoryChange::create([
            'company_id' => $this->company->id,
            'caravan_id' => $calf->id,
            'from_category_id' => $this->categoryId('TERNERO'),
            'to_category_id' => $this->categoryId('TERNERO'),
            'cause' => 'CORRECTION',
            'occurred_on' => now()->subDays(2)->toDateString(),
        ]);

        $response = $this->register(
            [['caravan_id' => $calf->id, 'destination_key' => 'dest', 'category_id' => $this->categoryId('VAQUILLONA')]],
            now()->subDays(5)->toDateString()
        );

        $response->assertStatus(422);
        $this->assertSame('FORBIDDEN_CATEGORY', $response->json('row_errors.0.errors.0.code'));
        $this->assertSame($this->source->id, (int) $calf->fresh()->batch_id);
    }

    public function test_a_declared_order_executed_from_the_screen_records_the_change(): void
    {
        $calf = $this->animal('HIST-E1', 'M', $this->categoryId('TERNERO'));
        $this->registerCastration($calf);

        $orderId = $this->apiAs('POST', '/transfer-orders', [
            'issue' => true,
            'source_batch_id' => $this->source->id,
            'destination_activity_id' => $this->activityId('INVERNADA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'category_mode' => 'DECLARED',
            'destinations' => [['key' => 'dest', 'label' => '', 'target_batch_id' => $this->target->id]],
            'animals' => [[
                'caravan_id' => $calf->id,
                'destination_key' => 'dest',
                'target_category_id' => $this->categoryId('NOVILLITO'),
                'target_subcategory_id' => null,
            ]],
        ])->json('id');

        $this->apiAs('POST', "/transfer-orders/{$orderId}/execute", ['movement_date' => now()->toDateString()])
            ->assertSuccessful();

        $change = CaravanCategoryChange::where('caravan_id', $calf->id)->firstOrFail();
        $this->assertSame($this->categoryId('TERNERO'), (int) $change->from_category_id);
        $this->assertSame($this->categoryId('NOVILLITO'), (int) $change->to_category_id);
        $this->assertSame('TRANSFER_ORDER', $change->source_type);
        $this->assertSame((int) $orderId, (int) $change->source_id);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param list<array<string, mixed>> $animals
     */
    private function register(array $animals, ?string $date = null)
    {
        return $this->apiAs('POST', '/transfer-orders/register', [
            'source_batch_id' => $this->source->id,
            'destination_activity_id' => $this->activityId('INVERNADA'),
            'destination_mode' => 'single',
            'movement_date' => $date ?? now()->toDateString(),
            'destinations' => [['key' => 'dest', 'label' => '', 'target_batch_id' => $this->target->id]],
            'animals' => $animals,
        ]);
    }

    private function animal(string $tag, string $sex, int $categoryId, ?int $subcategoryId = null): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->source->id,
            'identification' => $tag,
            'sex' => $sex,
            'teeth' => 0,
            'category_id' => $categoryId,
            'subcategory_id' => $subcategoryId,
        ]);
    }

    private function categoryId(string $code): int
    {
        return (int) AnimalCategory::where('code', $code)->value('id');
    }

    private function subcategoryId(string $categoryCode, string $code): int
    {
        return (int) AnimalSubcategory::where('category_id', $this->categoryId($categoryCode))->where('code', $code)->value('id');
    }

    private function activityId(string $code): int
    {
        return (int) Activity::withoutGlobalScopes()->where('code', $code)->value('id');
    }
}
