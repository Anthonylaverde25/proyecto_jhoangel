<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Services\BatchWeightService;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchWeight;
use App\Models\Caravan;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderMale;
use App\Models\WeighingType;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * A bull of a running service stays in his batch, the Torada (Potreros, Fase 2): it still holds him
 * as head, but its weights and composition describe the bulls that are home. His kilos show apart as
 * bulls on service, so the company's kilos are kept. The cows' batch never holds him.
 *
 * ANTHONY-TORO-TEST-004..006 are seeded APT.
 */
class BullsOnServiceBatchFiguresTest extends VeterinaryTestCase
{
    private Batch $rodeo;
    private Batch $bullPaddock;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->rodeo = $this->batch('Rodeo Figuras', $cria->id);
        $this->bullPaddock = $this->batch('Torada Figuras', $cria->id);
    }

    public function test_a_bull_on_service_stays_in_the_torada_as_stock_and_leaves_its_measures(): void
    {
        $bull = $this->herdWithBull();
        $pointsBefore = $this->rodeoPoints();

        $this->start([$bull->id])->assertStatus(201);

        $rodeo = $this->show($this->rodeo);
        $this->assertSame(2, $rodeo['caravans_count']);
        $this->assertSame(0, $rodeo['bulls_on_service_count']);
        $this->assertEqualsWithDelta(900.0, $rodeo['total_weight'], 0.01);
        $this->assertSame($pointsBefore, $this->rodeoPoints());

        $torada = $this->show($this->bullPaddock);
        $this->assertSame(1, $torada['caravans_count']);
        $this->assertSame(0, $torada['weighed_count']);
        $this->assertSame(1, $torada['bulls_on_service_count']);
        $this->assertSame(1, $torada['bulls_on_service_weighed_count']);
        $this->assertEqualsWithDelta(800.0, $torada['bulls_on_service_total_weight'], 0.01);
        // The company's kilos are kept: nobody counts the bull twice.
        $this->assertEqualsWithDelta(1700.0, $rodeo['total_weight'] + $torada['total_weight'] + $torada['bulls_on_service_total_weight'], 0.01);
    }

    public function test_the_torada_overview_names_the_bull_on_service_apart(): void
    {
        $bull = $this->herdWithBull();
        $orderId = (int) $this->start([$bull->id])->assertStatus(201)->json('id');

        $overview = $this->apiAs('GET', "/batches/{$this->bullPaddock->id}/overview")->assertOk()->json();
        $overview = $overview['data'] ?? $overview;

        $this->assertSame(0, array_sum(array_column($overview['category_composition'], 'count')));
        $this->assertCount(1, $overview['bulls_on_service']);
        $this->assertSame($bull->id, $overview['bulls_on_service'][0]['caravan_id']);
        $this->assertSame($orderId, $overview['bulls_on_service'][0]['order_id']);
        $this->assertEqualsWithDelta(800.0, $overview['bulls_on_service'][0]['weight'], 0.01);

        $rodeo = $this->apiAs('GET', "/batches/{$this->rodeo->id}/overview")->assertOk()->json();
        $this->assertSame([], ($rodeo['data'] ?? $rodeo)['bulls_on_service']);
    }

    public function test_the_caravan_list_marks_the_bull_on_service_in_his_torada(): void
    {
        $bull = $this->herdWithBull();
        $this->start([$bull->id])->assertStatus(201);

        $rows = $this->apiAs('GET', "/caravans/summary?batch_id={$this->bullPaddock->id}&per_page=10")->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertNotNull($rows[0]['service_order_code_on_stay']);
    }

    public function test_withdrawing_the_bull_brings_him_back_to_the_torada_measures(): void
    {
        $bull = $this->herdWithBull();
        $orderId = (int) $this->start([$bull->id])->assertStatus(201)->json('id');
        $pointsBefore = $this->rodeoPoints();

        $this->apiAs('POST', "/service-orders/{$orderId}/close-service", [
            'withdrawal_date' => '2026-12-30',
        ])->assertStatus(200);

        $this->assertSame($this->bullPaddock->id, (int) $bull->fresh()->batch_id);
        $this->assertSame($pointsBefore, $this->rodeoPoints());
        $paddock = $this->bullPaddock->fresh();
        $this->assertSame(1, (int) $paddock->weighed_count);
        $this->assertEqualsWithDelta(800.0, (float) $paddock->total_weight, 0.01);
    }

    public function test_an_order_that_is_not_running_does_not_hide_a_bull(): void
    {
        $this->cow('FIG-V-P1', 400);
        $bull = $this->bullIn('ANTHONY-TORO-TEST-005', 800);
        $bull->update(['batch_id' => $this->rodeo->id]);

        foreach (['PLANNED', 'CANCELLED'] as $index => $status) {
            $order = ServiceOrder::create([
                'company_id' => $this->company->id,
                'batch_id' => $this->rodeo->id,
                'code' => "SO-FIG-{$index}",
                'status' => $status,
                'service_type' => 'single',
                'planned_start_date' => '2026-12-01',
            ]);
            \App\Models\ServiceOrderBatch::forOrder($order, (int) $order->batch_id);
            ServiceOrderMale::create([
                'company_id' => $this->company->id,
                'service_order_id' => $order->id,
                'male_caravan_id' => $bull->id,
                'status' => 'ACTIVE',
            ]);
        }

        app(BatchWeightService::class)->recalculateBatchWeight($this->rodeo->id, BatchWeightCause::CONTROL);

        $rodeo = $this->rodeo->fresh();
        $this->assertSame(2, (int) $rodeo->weighed_count);
        $this->assertEqualsWithDelta(1200.0, (float) $rodeo->total_weight, 0.01);
    }

    public function test_a_movement_of_the_herd_still_opens_a_point(): void
    {
        $bull = $this->herdWithBull();
        $this->start([$bull->id])->assertStatus(201);
        $pointsBefore = $this->rodeoPoints();

        $this->cow('FIG-V-03', 300);
        app(BatchWeightService::class)->recalculateBatchWeight($this->rodeo->id, BatchWeightCause::MOVEMENT_IN);

        $this->assertSame($pointsBefore + 1, $this->rodeoPoints());
        $point = BatchWeight::where('batch_id', $this->rodeo->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(3, (int) $point->caravans_count);
        $this->assertEqualsWithDelta(1200.0, (float) $point->total_weight, 0.01);
        $this->assertSame(3, (int) $this->rodeo->fresh()->caravans_count);
    }

    /** @return array<string, mixed> */
    private function show(Batch $batch): array
    {
        $json = $this->apiAs('GET', "/batches/{$batch->id}")->assertOk()->json();

        return $json['data'] ?? $json;
    }

    /** Two weighed cows (400 and 500 kg) with a first point on their curve, and a weighed bull in the paddock. */
    private function herdWithBull(): Caravan
    {
        $this->cow('FIG-V-01', 400);
        $this->cow('FIG-V-02', 500);
        app(BatchWeightService::class)->recalculateBatchWeight($this->rodeo->id, BatchWeightCause::CONTROL);

        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', 800);
        app(BatchWeightService::class)->recalculateBatchWeight($this->bullPaddock->id, BatchWeightCause::CONTROL);

        return $bull;
    }

    private function rodeoPoints(): int
    {
        return BatchWeight::where('batch_id', $this->rodeo->id)->count();
    }

    private function start(array $bullIds)
    {
        return $this->apiAs('POST', "/batches/{$this->rodeo->id}/start-service", [
            'male_caravan_ids' => $bullIds,
            'planned_start_date' => '2026-11-01',
            'service_type' => count($bullIds) > 1 ? 'multi' : 'single',
            'is_controlled_service' => false,
        ]);
    }

    private function batch(string $name, int $activityId): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'is_active' => true,
            'activity_id' => $activityId,
        ]);
    }

    private function cow(string $tag, float $weight): Caravan
    {
        $cow = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->rodeo->id,
            'identification' => $tag,
            'sex' => 'H',
        ]);
        $this->weigh($cow, $weight);

        return $cow;
    }

    private function bullIn(string $tag, float $weight): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('identification', $tag)
            ->firstOrFail();
        $bull->update(['batch_id' => $this->bullPaddock->id]);
        $bull->weights()->update(['current' => false]);
        $this->weigh($bull, $weight);

        return $bull;
    }

    private function weigh(Caravan $caravan, float $weight): void
    {
        $caravan->weights()->create([
            'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::CONTROL),
            'weight' => $weight,
            'weighing_date' => '2026-10-01',
            'current' => true,
        ]);
    }
}
