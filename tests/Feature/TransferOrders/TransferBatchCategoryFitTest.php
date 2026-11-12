<?php

declare(strict_types=1);

namespace Tests\Feature\TransferOrders;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;

/**
 * A transfer sends each animal to a batch whose type receives the category it will have. The
 * screen filters the batches; the API enforces it when the order is issued and when it is executed
 * from a screen. A scanned sheet keeps its own rules for now.
 */
class TransferBatchCategoryFitTest extends \Tests\Feature\Veterinary\VeterinaryTestCase
{
    private Batch $source;
    private Batch $heifers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Cría Origen FIT',
            'activity_id' => $this->activityId('CRIA'),
            'is_active' => true,
        ]);

        $this->heifers = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Recría Vaquillonas FIT',
            'activity_id' => $this->activityId('RECRIA'),
            'batch_type_id' => $this->typeId('GROWING_HEIFERS'),
            'is_confined' => false,
            'is_active' => true,
        ]);
    }

    public function test_an_animal_that_keeps_its_category_is_refused_by_a_batch_that_does_not_take_it(): void
    {
        $male = $this->animal('FIT-K1', 'M');

        $this->emit([$male], 'KEEP')
            ->assertStatus(422)
            ->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, "el lote 'Recría Vaquillonas FIT'")
                && str_contains($message, 'que no recibe Ternero'));
    }

    public function test_the_declared_category_is_the_one_checked(): void
    {
        $female = $this->animal('FIT-D1', 'H');

        $this->emit([$female], 'DECLARED', [$female->id => [$this->categoryId('VAQUILLONA'), null]])->assertStatus(201);
    }

    public function test_a_replacement_heifer_never_goes_to_the_commercial_heifers(): void
    {
        $female = $this->animal('FIT-D2', 'H');

        $this->emit([$female], 'DECLARED', [
            $female->id => [$this->categoryId('VAQUILLONA'), $this->subcategoryId('VAQUILLONA', 'REPOSICION')],
        ])->assertStatus(422)->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');
    }

    public function test_a_new_batch_is_checked_by_the_type_it_declares(): void
    {
        $female = $this->animal('FIT-N1', 'H');

        $this->apiAs('POST', '/transfer-orders', [
            'issue' => true,
            'source_batch_id' => $this->source->id,
            'destination_activity_id' => $this->activityId('RECRIA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'destinations' => [[
                'key' => 'n', 'label' => '', 'new_batch_name' => 'Novillitos Nuevo FIT',
                'new_batch_type_id' => $this->typeId('GROWING_STEERS'), 'is_confined' => false,
            ]],
            'animals' => [['caravan_id' => $female->id, 'destination_key' => 'n']],
        ])->assertStatus(422)->assertJsonPath('code', 'BATCH_DOES_NOT_TAKE_CATEGORY');
    }

    public function test_an_at_chute_order_is_checked_when_executed_from_the_screen(): void
    {
        $male = $this->animal('FIT-C1', 'M');
        $female = $this->animal('FIT-C2', 'H');

        $orderId = (int) $this->emit([$male, $female], 'AT_CHUTE')->assertStatus(201)->json('id');

        // The male stays a calf: the heifers batch does not take it, and nothing moves.
        $response = $this->apiAs('POST', "/transfer-orders/{$orderId}/execute", ['animals' => [
            ['caravan_id' => $female->id, 'category_id' => $this->categoryId('VAQUILLONA')],
        ]]);

        $response->assertStatus(422);
        $this->assertSame(['BATCH_DOES_NOT_TAKE_CATEGORY'], collect($response->json('row_errors'))->pluck('errors.*.code')->flatten()->all());
        $this->assertSame('FIT-C1', $response->json('row_errors.0.caravana'));
        $this->assertSame($this->source->id, (int) $female->fresh()->batch_id);
    }

    public function test_a_scanned_sheet_keeps_its_own_rules_for_now(): void
    {
        $male = $this->animal('FIT-S1', 'M');
        $orderId = (int) $this->emit([$male], 'AT_CHUTE')->assertStatus(201)->json('id');

        $this->apiAs('POST', '/work-templates/cact-01/process', [
            'source_batch_id' => $this->source->id,
            'fecha_movimiento' => now()->toDateString(),
            'actividad_destino_id' => $this->activityId('RECRIA'),
            'transfer_order_id' => $orderId,
            'destinations' => [['key' => 'DESTINO', 'target_batch_id' => $this->heifers->id, 'new_batch' => null]],
            'rows' => [[
                'caravana' => 'FIT-S1', 'peso_actual' => null, 'dientes' => null,
                'destination_key' => 'DESTINO', 'cs_nueva' => null,
            ]],
        ])->assertSuccessful();

        $this->assertSame($this->heifers->id, (int) $male->fresh()->batch_id);
    }

    public function test_a_registered_movement_is_checked_with_the_category_it_declares(): void
    {
        $female = $this->animal('FIT-R1', 'H');

        $this->register($female, $this->categoryId('VAQUILLONA'))->assertStatus(201);

        $this->assertSame($this->heifers->id, (int) $female->fresh()->batch_id);
        $this->assertSame($this->categoryId('VAQUILLONA'), (int) $female->fresh()->category_id);
    }

    public function test_a_registered_movement_that_keeps_the_category_is_refused_on_its_row(): void
    {
        $female = $this->animal('FIT-R2', 'H');

        $response = $this->register($female, null);

        $response->assertStatus(422);
        $this->assertSame(['BATCH_DOES_NOT_TAKE_CATEGORY'], collect($response->json('row_errors'))->pluck('errors.*.code')->flatten()->all());
        $this->assertSame($this->source->id, (int) $female->fresh()->batch_id);
    }

    private function register(Caravan $animal, ?int $categoryId)
    {
        return $this->apiAs('POST', '/transfer-orders/register', [
            'source_batch_id' => $this->source->id,
            'destination_activity_id' => $this->activityId('RECRIA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'destinations' => [['key' => 'd', 'label' => '', 'target_batch_id' => $this->heifers->id]],
            'animals' => [[
                'caravan_id' => $animal->id,
                'destination_key' => 'd',
                ...($categoryId !== null ? ['category_id' => $categoryId, 'subcategory_id' => null] : []),
            ]],
        ]);
    }

    /**
     * @param list<Caravan> $animals
     * @param array<int, array{0: int, 1: ?int}> $targets
     */
    private function emit(array $animals, string $mode, array $targets = [])
    {
        return $this->apiAs('POST', '/transfer-orders', [
            'issue' => true,
            'source_batch_id' => $this->source->id,
            'destination_activity_id' => $this->activityId('RECRIA'),
            'destination_mode' => 'single',
            'movement_date' => now()->toDateString(),
            'category_mode' => $mode,
            'destinations' => [['key' => 'd', 'label' => '', 'target_batch_id' => $this->heifers->id]],
            'animals' => array_map(fn (Caravan $c) => [
                'caravan_id' => $c->id,
                'destination_key' => 'd',
                'target_category_id' => $targets[$c->id][0] ?? null,
                'target_subcategory_id' => $targets[$c->id][1] ?? null,
            ], $animals),
        ]);
    }

    private function animal(string $tag, string $sex): Caravan
    {
        return Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->source->id,
            'identification' => $tag,
            'sex' => $sex,
            'teeth' => 0,
            'category_id' => $this->categoryId('TERNERO'),
        ]);
    }

    private function typeId(string $code): int
    {
        return (int) BatchType::withoutGlobalScopes()->where('code', $code)->value('id');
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
