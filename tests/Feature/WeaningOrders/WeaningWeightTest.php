<?php

declare(strict_types=1);

namespace Tests\Feature\WeaningOrders;

use App\Core\Enums\WeighingSource;
use App\Core\Enums\WeighingTypeCode;
use App\Models\Caravan;
use App\Models\CaravanWeight;
use App\Models\WeaningOrderAnimal;
use App\Models\WeighingType;

/**
 * The weaning weight is the key figure of a cow-calf operation: a calf is weaned with its weight or
 * with the declaration that it was not weighed, and then it stays pending until it is weighed
 * within the days allowed.
 */
class WeaningWeightTest extends WeaningOrderTestCase
{
    public function test_a_calf_without_weight_and_without_the_declaration_is_refused(): void
    {
        $calf = $this->nursingCalf('WW-01', 'M');

        $this->register([$calf], ['not_weighed_rest' => false])
            ->assertStatus(422)
            ->assertJsonPath('row_errors.0.errors.0.code', 'WEIGHT_MISSING');
    }

    public function test_a_calf_declared_not_weighed_stays_pending_and_out_of_the_batch_average(): void
    {
        $weighed = $this->nursingCalf('WW-02', 'M');
        $notWeighed = $this->nursingCalf('WW-03', 'H');
        $this->birthWeight($notWeighed, 34);

        $this->register([$weighed, $notWeighed], [
            'not_weighed_rest' => false,
            'animals' => [
                ['caravan_id' => $weighed->id, 'destination_key' => 'd1', 'weight' => 180],
                ['caravan_id' => $notWeighed->id, 'destination_key' => 'd1', 'not_weighed' => true],
            ],
        ])->assertStatus(201);

        $this->assertTrue((bool) WeaningOrderAnimal::where('caravan_id', $notWeighed->id)->value('not_weighed'));
        $this->assertFalse((bool) WeaningOrderAnimal::where('caravan_id', $weighed->id)->value('not_weighed'));
        // The birth weight stays in the history but stops being the current one.
        $this->assertSame(1, CaravanWeight::where('caravan_id', $notWeighed->id)->count());
        $this->assertFalse(CaravanWeight::where('caravan_id', $notWeighed->id)->where('current', true)->exists());
        $this->assertEquals(180.0, (float) $this->weaningBatch->fresh()->current_weight);

        $pending = $this->apiAs('GET', '/weaning-orders/pending-weights')->assertOk();
        $this->assertSame(30, $pending->json('late_weight_days'));
        $this->assertSame(['WW-03'], array_column($pending->json('calves'), 'identification'));
        $this->assertSame(now()->addDays(30)->toDateString(), $pending->json('calves.0.weigh_by'));
    }

    public function test_the_weaning_weight_taken_later_closes_the_pending_calf(): void
    {
        $calf = $this->nursingCalf('WW-04', 'M');
        $this->register([$calf], ['weaning_date' => now()->subDays(3)->toDateString()])->assertStatus(201);

        // Before the weaning, or a calf that is not pending, is refused.
        $this->apiAs('POST', '/weaning-orders/pending-weights', [
            'weighing_date' => now()->subDays(5)->toDateString(),
            'weights' => [['caravan_id' => $calf->id, 'weight' => 175]],
        ])->assertStatus(422)->assertJsonPath('code', 'OUT_OF_WINDOW');
        $other = $this->nursingCalf('WW-05', 'H');
        $this->apiAs('POST', '/weaning-orders/pending-weights', [
            'weighing_date' => now()->toDateString(),
            'weights' => [['caravan_id' => $other->id, 'weight' => 160]],
        ])->assertStatus(422)->assertJsonPath('code', 'NOT_PENDING');

        $this->apiAs('POST', '/weaning-orders/pending-weights', [
            'weighing_date' => now()->toDateString(),
            'weights' => [['caravan_id' => $calf->id, 'weight' => 175]],
        ])->assertOk()->assertJsonPath('recorded', 1);

        $weight = CaravanWeight::where('caravan_id', $calf->id)->where('current', true)->first();
        $this->assertEquals(175.0, (float) $weight->weight);
        $this->assertSame(WeighingType::idOf(WeighingTypeCode::WEANING), (int) $weight->weighing_type_id);
        $this->assertSame([], $this->apiAs('GET', '/weaning-orders/pending-weights')->json('calves'));
    }

    public function test_any_weighing_after_the_weaning_takes_the_calf_off_the_list(): void
    {
        $calf = $this->nursingCalf('WW-06', 'M');
        $this->register([$calf], ['weaning_date' => now()->subDays(2)->toDateString()])->assertStatus(201);

        CaravanWeight::create([
            'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::CONTROL),
            'caravan_id' => $calf->id,
            'weight' => 170,
            'current' => true,
            'weighing_date' => now()->toDateString(),
        ]);

        $this->assertSame([], $this->apiAs('GET', '/weaning-orders/pending-weights')->json('calves'));
    }

    public function test_a_calf_weaned_longer_ago_than_the_window_is_no_longer_pending(): void
    {
        $calf = $this->nursingCalf('WW-07', 'M', null, now()->subMonths(9)->toDateString());
        $this->register([$calf], ['weaning_date' => now()->subDays(31)->toDateString()])->assertStatus(201);

        $this->assertSame([], $this->apiAs('GET', '/weaning-orders/pending-weights')->json('calves'));
    }

    public function test_an_order_executed_without_weights_needs_the_declaration(): void
    {
        $calf = $this->nursingCalf('WW-08', 'M');
        $id = (int) $this->emitSingle([$calf])->assertStatus(201)->json('id');

        $this->apiAs('POST', "/weaning-orders/{$id}/execute", ['not_weighed_rest' => false])
            ->assertStatus(422)
            ->assertJsonPath('row_errors.0.errors.0.code', 'WEIGHT_MISSING');

        $this->apiAs('POST', "/weaning-orders/{$id}/execute", ['not_weighed_rest' => true])->assertStatus(201);
        $this->assertTrue((bool) WeaningOrderAnimal::where('caravan_id', $calf->id)->value('not_weighed'));
    }

    public function test_an_ai_weaning_without_weights_asks_and_records_only_when_told(): void
    {
        $this->nursingCalf('WW-09', 'M');
        $payload = [
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'target_batch_id' => $this->weaningBatch->id]],
            'calves' => [['caravan' => 'WW-09']],
        ];

        $check = $this->apiAs('POST', '/weaning-orders/ai-register', [...$payload, 'dry_run' => true, 'not_weighed_rest' => false]);
        $check->assertOk();
        $this->assertSame(['WEIGHT_MISSING'], array_column($check->json('data.problems'), 'kind'));

        $done = $this->apiAs('POST', '/weaning-orders/ai-register', [...$payload, 'not_weighed_rest' => true]);
        $done->assertStatus(201);
        $this->assertTrue($done->json('data.results.0.not_weighed'));
    }

    /**
     * @param Caravan[] $calves
     * @param array<string, mixed> $overrides
     */
    private function register(array $calves, array $overrides = [])
    {
        return $this->apiAs('POST', '/weaning-orders/register', [
            'destination_mode' => 'single',
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]],
            'animals' => array_map(fn (Caravan $c) => ['caravan_id' => $c->id, 'destination_key' => 'd1'], $calves),
            ...$overrides,
        ]);
    }

    private function birthWeight(Caravan $calf, float $kg): void
    {
        CaravanWeight::create([
            'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::BIRTH),
            'caravan_id' => $calf->id,
            'weight' => $kg,
            'current' => true,
            'source' => WeighingSource::BIRTH->value,
            'weighing_date' => now()->subMonths(7)->toDateString(),
        ]);
    }
}
