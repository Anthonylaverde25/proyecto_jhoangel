<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Core\Enums\PaddockStaySource;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\CaravanMovement;
use App\Models\Paddock;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderIncident;
use App\Models\ServiceOrderLocation;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * Etapa 2.2 (Potreros, Fase 2): a natural service starts over the batches that share a place; the
 * bulls stay in their Torada. Exercises 1 and 2 of 08_simulacion_servicio_en_potrero.md.
 */
class ServiceInPaddockStartTest extends VeterinaryTestCase
{
    private Batch $cows;
    private Batch $heifers;
    private Batch $torada;
    private Paddock $south;

    protected function setUp(): void
    {
        parent::setUp();

        $cria = Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría']);
        $this->cows = $this->batch('Vientres 1', $cria->id);
        $this->heifers = $this->batch('Vientres 2', $cria->id);
        $this->torada = $this->batch('Torada', $cria->id);
        $this->south = Paddock::create(['company_id' => $this->company->id, 'name' => 'Potrero Sur', 'kind' => 'PASTURE', 'area_ha' => 120, 'is_active' => true]);
        foreach ([$this->cows, $this->heifers] as $batch) {
            BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'paddock_id' => $this->south->id, 'entered_on' => '2026-11-01', 'source' => 'MANUAL']);
        }
        for ($n = 1; $n <= 3; $n++) {
            $this->female("V-00{$n}", $this->cows);
            $this->female("Q-00{$n}", $this->heifers);
        }
    }

    public function test_one_bull_serves_both_batches_and_stays_in_the_torada(): void
    {
        $bull = $this->bullInTorada('ANTHONY-TORO-TEST-004');

        $orderId = (int) $this->start([$bull->id], [$this->heifers->id])->assertStatus(201)->json('id');

        $this->assertSame($this->torada->id, (int) $bull->fresh()->batch_id);
        $this->assertFalse(CaravanMovement::where('caravan_id', $bull->id)->exists());
        $this->assertEqualsCanonicalizing([$this->cows->id, $this->heifers->id], ServiceOrderBatch::where('service_order_id', $orderId)->whereNull('served_until')->pluck('batch_id')->all());
        $location = ServiceOrderLocation::where('service_order_id', $orderId)->whereNull('left_on')->sole();
        $this->assertSame($this->south->id, (int) $location->paddock_id);
        $this->assertSame(PaddockStaySource::SERVICE_START->value, $location->source);

        $exposed = ServiceOrderFemale::where('service_order_id', $orderId)->get();
        $this->assertCount(6, $exposed);
        foreach ($exposed as $row) {
            $this->assertSame((int) Caravan::find($row->female_caravan_id)->batch_id, (int) $row->exposed_batch_id);
        }
    }

    public function test_three_bulls_stay_as_torada_head_and_keep_their_kilos(): void
    {
        $bulls = array_map(fn (string $tag) => $this->bullInTorada($tag), ['ANTHONY-TORO-TEST-004', 'ANTHONY-TORO-TEST-005', 'ANTHONY-TORO-TEST-006']);
        app(\App\Core\Services\BatchWeightService::class)->recalculateBatchWeight($this->torada->id, \App\Core\Enums\BatchWeightCause::CONTROL);
        $kilos = (float) $this->torada->fresh()->total_weight;

        $this->start(array_map(fn (Caravan $b) => $b->id, $bulls), [$this->heifers->id])->assertStatus(201);

        foreach ($bulls as $bull) {
            $this->assertSame($this->torada->id, (int) $bull->fresh()->batch_id);
        }
        $torada = Batch::query()->withBullsOnService()->findOrFail($this->torada->id);
        $this->assertSame(3, (int) $torada->caravans_count);
        $this->assertSame(3, (int) $torada->bulls_on_service_count);
        // Out on service, the bulls leave what the Torada measures; their kilos show apart.
        $this->assertSame(0, Caravan::query()->resident()->where('batch_id', $this->torada->id)->count());
        $this->assertEqualsWithDelta($kilos, (float) $torada->total_weight + (float) $torada->bulls_on_service_total_weight, 0.01);
    }

    public function test_choosing_another_paddock_takes_the_batches_there_on_the_start_day(): void
    {
        $north = Paddock::create(['company_id' => $this->company->id, 'name' => 'Potrero Norte', 'kind' => 'PASTURE', 'area_ha' => 100, 'is_active' => true]);
        $bull = $this->bullInTorada('ANTHONY-TORO-TEST-004');

        $orderId = (int) $this->start([$bull->id], [$this->heifers->id], ['paddock_id' => $north->id])->assertStatus(201)->json('id');

        foreach ([$this->cows, $this->heifers] as $batch) {
            $stay = BatchPaddockStay::where('batch_id', $batch->id)->whereNull('left_on')->sole();
            $this->assertSame($north->id, (int) $stay->paddock_id);
            $this->assertSame('2026-12-05', $stay->entered_on->format('Y-m-d'));
            $this->assertSame(PaddockStaySource::SERVICE_START->value, $stay->source);
        }
        $this->assertSame($north->id, (int) ServiceOrderLocation::where('service_order_id', $orderId)->sole()->paddock_id);
    }

    public function test_an_unregistered_place_records_no_paddock(): void
    {
        $bull = $this->bullInTorada('ANTHONY-TORO-TEST-004');

        $orderId = (int) $this->start([$bull->id], [], ['unregistered_place' => true])->assertStatus(201)->json('id');

        $this->assertNull(ServiceOrderLocation::where('service_order_id', $orderId)->sole()->paddock_id);
        $this->assertSame($this->south->id, (int) BatchPaddockStay::where('batch_id', $this->cows->id)->whereNull('left_on')->sole()->paddock_id);
    }

    public function test_a_service_started_where_another_services_bulls_are_joins_it_without_merging(): void
    {
        $first = (int) $this->start([$this->bullInTorada('ANTHONY-TORO-TEST-004')->id], [$this->heifers->id])->assertStatus(201)->json('id');
        $late = $this->batch('Vientres 3', (int) $this->cows->activity_id);
        $this->female('L-001', $late);

        // Another batch starts its service in the same paddock: both stay there, each with its own order.
        $second = (int) $this->start([$this->bullInTorada('ANTHONY-TORO-TEST-005')->id], [], ['paddock_id' => $this->south->id], $late)
            ->assertStatus(201)->json('id');

        $this->assertNotSame($first, $second);
        foreach ([$first, $second] as $orderId) {
            $this->assertSame($this->south->id, (int) ServiceOrderLocation::where('service_order_id', $orderId)->whereNull('left_on')->sole()->paddock_id);
            $this->assertSame(1, ServiceOrderIncident::where('service_order_id', $orderId)->where('type', 'SERVICES_JOINED')->count());
        }
    }

    /** @param list<int> $otherBatchIds */
    private function start(array $bullIds, array $otherBatchIds, array $extra = [], ?Batch $from = null)
    {
        return $this->apiAs('POST', '/batches/' . ($from ?? $this->cows)->id . '/start-service', [
            'male_caravan_ids' => $bullIds,
            'served_batch_ids' => $otherBatchIds,
            'planned_start_date' => '2026-12-05',
            'service_type' => count($bullIds) > 1 ? 'multi' : 'single',
        ] + $extra);
    }

    private function batch(string $name, int $activityId): Batch
    {
        return Batch::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'activity_id' => $activityId]);
    }

    private function female(string $tag, Batch $batch): Caravan
    {
        return Caravan::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'identification' => $tag, 'sex' => 'H', 'teeth' => 4]);
    }

    private function bullInTorada(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', $tag)->firstOrFail();
        $bull->update(['batch_id' => $this->torada->id]);

        return $bull;
    }
}
