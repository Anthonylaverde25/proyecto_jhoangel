<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanMovement;
use App\Models\CaravanWeight;
use App\Models\Paddock;
use App\Models\ServiceOrderHistory;
use App\Core\Enums\WeighingTypeCode;
use App\Models\TransferOrder;
use App\Models\WeighingType;

/**
 * What the heifers of a Recría batch are for once they go to a service: asked per batch, applied
 * the day the service starts and never moving anybody; and «Pasar a Recría» from Invernada.
 */
class HeiferDestinationTest extends ServiceFieldTestCase
{
    private int $heifer;
    private int $replacement;
    private int $slaughter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->heifer = (int) AnimalCategory::updateOrCreate(['code' => 'VAQUILLONA'], ['name' => 'Vaquillona', 'sex' => 'H', 'is_active' => true])->id;
        $this->replacement = (int) AnimalSubcategory::updateOrCreate(['category_id' => $this->heifer, 'code' => 'REPOSICION'], ['name' => 'Reposición', 'target_weight_min' => 270, 'is_active' => true])->id;
        $this->slaughter = (int) AnimalSubcategory::updateOrCreate(['category_id' => $this->heifer, 'code' => 'DESCARTE_FAENA'], ['name' => 'Descarte / Faena', 'is_active' => true])->id;
    }

    public function test_a_commercial_batch_is_asked_and_becomes_replacement_with_its_type(): void
    {
        $batch = $this->heifers('Vaquillonas 3', 'GROWING_HEIFERS', 3);

        $this->start($batch)->assertStatus(422)->assertJsonValidationErrors("place_decisions.heifers:{$batch->id}");
        $orderId = (int) $this->start($batch, decisions: $this->answer("heifers:{$batch->id}", 'TO_REPLACEMENT'))->assertSuccessful()->json('id');

        $this->assertSame([$this->replacement], Caravan::where('batch_id', $batch->id)->distinct()->pluck('subcategory_id')->all());
        $this->assertSame('GROWING_REPLACEMENT_FEMALES', $batch->fresh()->batchType->code);
        $this->assertSame('RECRIA', $batch->fresh()->activity->code);
        $this->assertSame('REPLACEMENT', $this->row($orderId, $batch)->heifer_destination);
        $this->assertSame(0, CaravanMovement::whereIn('caravan_id', $this->femaleIds($batch))->count());

        $change = CaravanCategoryChange::where('caravan_id', $this->femaleIds($batch)[0])->firstOrFail();
        $this->assertSame(['MANAGEMENT_DECISION', 'SERVICE_ORDER', $orderId, $this->day(-30)], [$change->cause, $change->source_type, (int) $change->source_id, $change->occurred_on->toDateString()]);
        $this->assertTrue(ServiceOrderHistory::where('service_order_id', $orderId)->where('action_reason', 'like', '3 vaquillonas de Vaquillonas 3 pasan a Reposición y el lote queda%')->exists());
    }

    public function test_deciding_later_changes_nothing_but_is_on_record(): void
    {
        $batch = $this->heifers('Vaquillonas 4', 'GROWING_HEIFERS', 2);

        $orderId = (int) $this->start($batch, decisions: $this->answer("heifers:{$batch->id}", 'DECIDE_LATER'))->assertSuccessful()->json('id');

        $this->assertNull(Caravan::where('batch_id', $batch->id)->value('subcategory_id'));
        $this->assertSame('GROWING_HEIFERS', $batch->fresh()->batchType->code);
        $this->assertSame('UNDECIDED', $this->row($orderId, $batch)->heifer_destination);
    }

    public function test_who_is_asked_and_with_which_words(): void
    {
        $growing = $this->heifers('Recría General', null, 2);
        $slaughter = $this->heifers('Operativo Cría', null, 3, $this->cria);
        Caravan::whereKey($this->femaleIds($slaughter)[0])->update(['subcategory_id' => $this->slaughter]);
        $breeding = $this->heifers('Vaquillonas de Cría', null, 2, $this->cria);
        $ready = $this->heifers('Reposición', 'GROWING_REPLACEMENT_FEMALES', 2);
        Caravan::where('batch_id', $ready->id)->update(['subcategory_id' => $this->replacement]);

        $this->assertStringContainsString('2 vaquillonas de Recría General no tienen un destino registrado', (string) $this->question($growing)['message']);
        $this->assertStringContainsString('1 de las 3 vaquillonas de Operativo Cría tenía otro destino: engorde o venta', (string) $this->question($slaughter)['message']);
        $this->assertNull($this->question($breeding));
        $this->assertNull($this->question($ready));
    }

    public function test_the_type_stays_when_part_of_the_batch_does_not_fit_in_the_replacement_one(): void
    {
        $batch = $this->heifers('Recría Mixta', 'GROWING_MIXED', 2);
        $steer = $this->female($batch, 'MIX-NOV');
        $steer->update(['sex' => 'M', 'category_id' => AnimalCategory::updateOrCreate(['code' => 'NOVILLITO'], ['name' => 'Novillito', 'sex' => 'M', 'is_active' => true])->id]);

        $this->start($batch, decisions: $this->answer("heifers:{$batch->id}", 'TO_REPLACEMENT'))->assertSuccessful();

        $this->assertSame('GROWING_MIXED', $batch->fresh()->batchType->code);
        $this->assertSame(2, Caravan::where('batch_id', $batch->id)->where('subcategory_id', $this->replacement)->count());
    }

    public function test_light_or_unweighed_heifers_are_told_and_do_not_block(): void
    {
        $batch = $this->heifers('Vaquillonas 5', 'GROWING_HEIFERS', 3);
        [$light, $heavy] = $this->femaleIds($batch);
        $type = ['weighing_type_id' => WeighingType::firstOrCreate(['code' => WeighingTypeCode::CONTROL->value], ['name' => 'Control'])->id];
        CaravanWeight::create($type + ['caravan_id' => $light, 'weight' => 210, 'current' => true, 'weighing_date' => $this->day(-40)]);
        CaravanWeight::create($type + ['caravan_id' => $heavy, 'weight' => 310, 'current' => true, 'weighing_date' => $this->day(-40)]);

        $notices = implode(' ', $this->review($batch)->json('place.notices'));

        $this->assertStringContainsString('1 pesa menos de 270 kg y 1 no tiene peso', $notices);
    }

    public function test_a_later_category_change_is_not_overwritten(): void
    {
        $batch = $this->heifers('Vaquillonas 6', 'GROWING_HEIFERS', 2);
        $first = Caravan::find($this->femaleIds($batch)[0]);
        CaravanCategoryChange::create(['company_id' => $this->company->id, 'caravan_id' => $first->id, 'to_category_id' => $this->heifer, 'cause' => 'MANAGEMENT_DECISION', 'occurred_on' => $this->day(-5)]);

        $errors = $this->start($batch, decisions: $this->answer("heifers:{$batch->id}", 'TO_REPLACEMENT'))->assertStatus(422)->json('errors');
        $this->assertStringContainsString($first->identification, $errors["place_decisions.heifers:{$batch->id}"][0]);

        $this->start($batch, decisions: $this->answer("heifers:{$batch->id}", 'DECIDE_LATER'))->assertSuccessful();
    }

    public function test_the_plan_keeps_the_answer_and_applies_it_on_the_day(): void
    {
        $batch = $this->heifers('Vaquillonas 7', 'GROWING_HEIFERS', 2);
        $this->issue($batch)->assertStatus(422)->assertJsonValidationErrors("lots.0.place_decisions.heifers:{$batch->id}");
        $orderId = (int) $this->issue($batch, $this->answer("heifers:{$batch->id}", 'TO_REPLACEMENT'))->assertSuccessful()->json('orders.0.id');

        $this->assertNull(Caravan::where('batch_id', $batch->id)->value('subcategory_id'));
        $this->assertSame('REPLACEMENT', $this->row($orderId, $batch)->heifer_destination);

        $this->startPlanned($orderId)->assertSuccessful();

        $this->assertSame(2, Caravan::where('batch_id', $batch->id)->where('subcategory_id', $this->replacement)->count());
        $this->assertSame('REPLACEMENT', $this->row($orderId, $batch)->heifer_destination);
    }

    public function test_heifers_that_came_after_the_plan_are_asked_again_and_it_says_why(): void
    {
        $batch = $this->heifers('Vaquillonas 8', 'GROWING_HEIFERS', 2);
        $orderId = (int) $this->issue($batch, $this->answer("heifers:{$batch->id}", 'TO_REPLACEMENT'))->json('orders.0.id');
        $this->female($batch, 'V8-NUEVA', ['category_id' => $this->heifer]);

        $group = collect($this->apiAs('POST', '/service-orders/start-review', ['service_order_id' => $orderId, 'start_date' => $this->day(0)])->json('place.groups'))->firstWhere('kind', 'HEIFERS');
        $this->assertSame('Se pregunta de nuevo porque llegó 1 vaquillona después de planificar.', $group['note'] ?? null);
        $this->startPlanned($orderId)->assertStatus(422);
        $this->startPlanned($orderId, $this->answer("heifers:{$batch->id}", 'DECIDE_LATER'))->assertSuccessful();

        $this->assertNull(Caravan::where('batch_id', $batch->id)->whereNotNull('subcategory_id')->value('id'));
    }

    public function test_the_answer_of_a_plan_can_be_changed_before_it_starts(): void
    {
        $batch = $this->heifers('Vaquillonas 9', 'GROWING_HEIFERS', 2);
        $orderId = (int) $this->issue($batch, $this->answer("heifers:{$batch->id}", 'TO_REPLACEMENT'))->json('orders.0.id');

        $this->apiAs('PATCH', "/service-orders/{$orderId}/planned", [
            'start_date' => $this->day(20),
            'male_caravan_ids' => $this->bullsOf($orderId),
            'place_decisions' => $this->answer("heifers:{$batch->id}", 'DECIDE_LATER'),
        ])->assertSuccessful();

        $this->assertSame('UNDECIDED', $this->row($orderId, $batch)->heifer_destination);
    }

    public function test_a_batch_that_joins_a_running_service_is_asked_too(): void
    {
        $north = $this->paddock('Norte HD');
        $cows = $this->batch('Vacas HD', $this->cria, $north, 2);
        $orderId = (int) $this->start($cows)->assertSuccessful()->json('id');
        $batch = $this->heifers('Vaquillonas 10', 'GROWING_HEIFERS', 2, null, $this->paddock('Sur HD'));
        $joins = $this->answer("batch:{$batch->id}", 'INCLUDE');

        $this->move($batch, $north, decisions: $joins)->assertStatus(422)->assertJsonValidationErrors("place_decisions.heifers:{$batch->id}");
        $this->move($batch, $north, decisions: [...$joins, ...$this->answer("heifers:{$batch->id}", 'TO_REPLACEMENT')])->assertSuccessful();

        $this->assertSame('REPLACEMENT', $this->row($orderId, $batch)->heifer_destination);
        $this->assertSame(2, Caravan::where('batch_id', $batch->id)->where('subcategory_id', $this->replacement)->count());
    }

    public function test_a_batch_left_unplanned_is_not_asked(): void
    {
        $north = $this->paddock('Norte HU');
        $orderId = (int) $this->start($this->batch('Vacas HU', $this->cria, $north, 2))->json('id');
        $batch = $this->heifers('Vaquillonas 11', 'GROWING_HEIFERS', 2, null, $this->paddock('Sur HU'));

        $this->move($batch, $north, decisions: $this->answer("batch:{$batch->id}", 'ACCEPT'))->assertSuccessful();

        $this->assertNull($this->row($orderId, $batch)->heifer_destination);
    }

    public function test_passing_to_growing_opens_the_batch_in_the_same_paddock(): void
    {
        $north = $this->paddock('Norte PG');
        $source = $this->heifers('Invernada PG', null, 3, $this->invernada, $north);
        $ids = array_slice($this->femaleIds($source), 0, 2);

        $response = $this->pass($source, $ids, ['new_batch' => ['name' => 'Entore 2026', 'is_confined' => false], 'heifer_destination' => 'REPLACEMENT'])->assertStatus(201);

        $target = Batch::findOrFail($response->json('batch_id'));
        $this->assertSame(['Entore 2026', 'GROWING_REPLACEMENT_FEMALES', 'RECRIA'], [$target->name, $target->batchType->code, $target->activity->code]);
        $this->assertDatabaseHas('batch_paddock_stays', ['batch_id' => $target->id, 'paddock_id' => $north->id, 'left_on' => null]);
        $this->assertSame(2, Caravan::where('batch_id', $target->id)->where('subcategory_id', $this->replacement)->count());
        $this->assertSame(2, CaravanMovement::where('to_batch_id', $target->id)->count());
        $this->assertSame('EXECUTED', TransferOrder::where('code', $response->json('order_code'))->value('status'));
    }

    public function test_passing_to_an_existing_batch_and_what_it_refuses(): void
    {
        $north = $this->paddock('Norte PE');
        $source = $this->heifers('Invernada PE', null, 2, $this->invernada, $north);
        $target = $this->heifers('Vaquillonas PE', 'GROWING_HEIFERS', 1, null, $north);
        $far = $this->heifers('Vaquillonas Lejos', 'GROWING_HEIFERS', 1, null, $this->paddock('Sur PE'));
        $ids = $this->femaleIds($source);

        $this->pass($source, $ids, ['target_batch_id' => $far->id, 'heifer_destination' => 'UNDECIDED'])->assertStatus(422)->assertJsonValidationErrors('target_batch_id');
        // A commercial batch does not receive replacement heifers: nothing is saved.
        $this->pass($source, $ids, ['target_batch_id' => $target->id, 'heifer_destination' => 'REPLACEMENT'])->assertStatus(422);
        $this->assertSame(0, TransferOrder::count());
        $this->assertSame(2, Caravan::where('batch_id', $source->id)->count());

        $this->pass($source, $ids, ['target_batch_id' => $target->id, 'heifer_destination' => 'UNDECIDED'])->assertStatus(201);
        $this->assertSame(3, Caravan::where('batch_id', $target->id)->count());
    }

    public function test_a_failure_half_way_leaves_no_new_batch(): void
    {
        $source = $this->heifers('Invernada PF', null, 2, $this->invernada, $this->paddock('Norte PF'));
        $ids = $this->femaleIds($source);
        Caravan::whereKey($ids[1])->update(['identification' => null]);

        $this->pass($source, $ids, ['new_batch' => ['name' => 'No queda', 'is_confined' => false], 'heifer_destination' => 'UNDECIDED'])->assertStatus(422);

        $this->assertFalse(Batch::where('name', 'No queda')->exists());
        $this->assertSame(2, Caravan::where('batch_id', $source->id)->count());
    }

    private function heifers(string $name, ?string $typeCode, int $count, ?int $activityId = null, ?Paddock $paddock = null): Batch
    {
        $batch = $this->batch($name, $activityId ?? $this->recria, $paddock, $count);
        if ($typeCode !== null) {
            $batch->update(['batch_type_id' => BatchType::withoutGlobalScopes()->where('code', $typeCode)->value('id')]);
        }
        Caravan::where('batch_id', $batch->id)->update(['category_id' => $this->heifer]);

        return $batch;
    }

    private function review(Batch $batch): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', '/service-orders/start-review', [
            'batch_id' => $batch->id,
            'start_date' => $this->day(-5),
            'service_method' => 'NATURAL',
            'male_caravan_ids' => [$this->bull(self::BULL_1)->id],
        ])->assertSuccessful();
    }

    /** @return array<string, mixed>|null */
    private function question(Batch $batch): ?array
    {
        return collect($this->review($batch)->json('place.groups') ?? [])->firstWhere('kind', 'HEIFERS');
    }

    /** @param list<array<string, mixed>> $decisions */
    private function issue(Batch $batch, array $decisions = []): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => $this->day(15),
            'lots' => [['batch_id' => $batch->id, 'male_caravan_ids' => [$this->bull(self::BULL_2)->id], 'place_decisions' => $decisions]],
        ]);
    }

    /** @param list<array<string, mixed>> $decisions */
    private function startPlanned(int $orderId, array $decisions = []): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', "/service-orders/{$orderId}/start", ['start_date' => $this->day(0), 'place_decisions' => $decisions]);
    }

    /** @param list<int> $ids @param array<string, mixed> $extra */
    private function pass(Batch $source, array $ids, array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', "/batches/{$source->id}/pass-to-growing", $extra + ['caravan_ids' => $ids, 'date' => $this->day(0)]);
    }
}
