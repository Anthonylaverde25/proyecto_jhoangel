<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\Batch;
use App\Models\BirthOrder;
use App\Models\BirthOrderAnimal;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\ServiceOrder;

/**
 * One birth order per calving season: registering calvings never leaves one order per calving. The
 * season's first calving opens the order of its service order with every female still pregnant in
 * it, wherever she was moved; the next calvings go into that order until the last one closes it.
 */
class CalvingSeasonOrderTest extends BirthOrderTestCase
{
    private int $orderSequence = 0;

    public function test_the_first_calving_opens_the_order_of_its_service_with_every_pregnant_female(): void
    {
        $service = $this->closedService();
        $a = $this->pregnantOf('CS-A1', $service);
        $b = $this->pregnantOf('CS-A2', $service);
        // Moved after the service: still part of its season.
        $moved = $this->pregnantOf('CS-A3', $service, $this->breedingB);
        $otherService = $this->pregnantOf('CS-A4', $this->closedService());

        $response = $this->register([$this->live($a, 'CS-A1C')])->assertStatus(201);

        $response->assertJsonPath('orders.0.created', true);
        $response->assertJsonPath('order.status', 'PARTIAL');
        $response->assertJsonPath('order.kind', 'REGISTERED');
        $roll = collect($response->json('order.animals'))->pluck('status', 'caravan_id');
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $moved->id], $roll->keys()->all());
        $this->assertSame('BORN', $roll[$a->id]);
        $this->assertSame('PENDING', $roll[$b->id]);
        $this->assertSame('PENDING', $roll[$moved->id]);
        $this->assertArrayNotHasKey($otherService->id, $roll->all());
        $this->assertStringContainsString('1 de 3 resueltas', $response->json('message'));
    }

    public function test_the_next_calvings_go_into_the_same_order_until_the_last_closes_it(): void
    {
        $service = $this->closedService();
        $a = $this->pregnantOf('CS-B1', $service);
        $b = $this->pregnantOf('CS-B2', $service);
        $c = $this->pregnantOf('CS-B3', $service);

        $orderId = (int) $this->register([$this->live($a, 'CS-B1C')])->assertStatus(201)->json('order.id');
        $orders = BirthOrder::count();

        $second = $this->register([$this->live($b, 'CS-B2C')])->assertStatus(201);
        $second->assertJsonPath('order.id', $orderId);
        $second->assertJsonPath('orders.0.created', false);
        $second->assertJsonPath('order.status', 'PARTIAL');

        $last = $this->register([['caravan_id' => $c->id, 'outcome' => 'STILLBORN', 'birth_date' => now()->toDateString()]])->assertStatus(201);
        $last->assertJsonPath('order.id', $orderId);
        $last->assertJsonPath('order.status', 'EXECUTED');

        $this->assertSame($orders, BirthOrder::count());
    }

    public function test_a_pregnancy_of_the_service_found_later_joins_its_open_order(): void
    {
        $service = $this->closedService();
        $a = $this->pregnantOf('CS-C1', $service);
        $this->pregnantOf('CS-C2', $service);
        $orderId = (int) $this->register([$this->live($a, 'CS-C1C')])->json('order.id');

        // Diagnosed pregnant at a later round (re-tacto) and kept in the batch she was moved to.
        $late = $this->pregnantOf('CS-C3', $service, $this->breedingB);
        $orders = BirthOrder::count();

        $response = $this->register([$this->live($late, 'CS-C3C')])->assertStatus(201);

        $response->assertJsonPath('order.id', $orderId);
        $this->assertSame($orders, BirthOrder::count());
        $line = BirthOrderAnimal::where('birth_order_id', $orderId)->where('mother_caravan_id', $late->id)->firstOrFail();
        $this->assertTrue((bool) $line->unplanned);
        $this->assertSame('BORN', $line->status);
        // The calf is born where its mother is.
        $this->assertSame($this->breedingB->id, (int) Caravan::where('identification', 'CS-C3C')->value('batch_id'));
    }

    public function test_calvings_of_two_services_go_to_one_order_each(): void
    {
        $first = $this->pregnantOf('CS-D1', $this->closedService());
        $second = $this->pregnantOf('CS-D2', $this->closedService());
        $orders = BirthOrder::count();

        $response = $this->register([$this->live($first, 'CS-D1C'), $this->live($second, 'CS-D2C')])->assertStatus(201);

        $this->assertCount(2, $response->json('orders'));
        $this->assertSame($orders + 2, BirthOrder::count());
    }

    public function test_a_new_order_cannot_take_females_of_an_open_season(): void
    {
        $service = $this->closedService();
        $a = $this->pregnantOf('CS-E1', $service);
        $b = $this->pregnantOf('CS-E2', $service);
        $code = $this->register([$this->live($a, 'CS-E1C')])->json('order.code');

        $response = $this->emit([$b])->assertStatus(422)->assertJsonPath('code', 'ANIMAL_IN_OPEN_ORDER');

        $this->assertStringContainsString($code, $response->json('message'));
        $this->assertStringContainsString('reimprimí sus pendientes', $response->json('message'));
    }

    public function test_dictated_calvings_one_at_a_time_leave_one_order(): void
    {
        $service = $this->closedService();
        $a = $this->pregnantOf('CS-F1', $service);
        $b = $this->pregnantOf('CS-F2', $service);
        $this->pregnantOf('CS-F3', $service);
        $orders = BirthOrder::count();

        $first = $this->apiAs('POST', '/birth-orders/ai-births', ['births' => [
            ['caravan' => $a->identification, 'outcome' => 'LIVE', 'calf_sex' => 'H', 'calf_tag' => 'CS-F1C'],
        ]])->assertCreated();
        $first->assertJsonPath('data.orders.0.created', true);
        $first->assertJsonPath('data.orders.0.resolved', 1);
        $first->assertJsonPath('data.orders.0.head_count', 3);

        $second = $this->apiAs('POST', '/birth-orders/ai-births', ['births' => [
            ['caravan' => $b->identification, 'outcome' => 'LIVE', 'calf_sex' => 'M', 'calf_tag' => 'CS-F2C'],
        ]])->assertCreated();
        $second->assertJsonPath('data.orders.0.created', false);
        $second->assertJsonPath('data.orders.0.code', $first->json('data.orders.0.code'));
        $second->assertJsonPath('data.orders.0.resolved', 2);

        $this->assertSame($orders + 1, BirthOrder::count());
    }

    public function test_a_blank_sheet_opens_the_season_order_and_the_next_one_loads_into_it(): void
    {
        $service = $this->closedService();
        $a = $this->pregnantOf('CS-G1', $service);
        $b = $this->pregnantOf('CS-G2', $service, $this->breedingB);
        $this->pregnantOf('CS-G3', $service);
        $orders = BirthOrder::count();

        $first = $this->scan(null, [$this->liveRow($a, 'CS-G1C')])->assertStatus(201);
        $first->assertJsonPath('data.birth_order.season_order', 'opened');
        $first->assertJsonPath('data.birth_order.status', 'PARTIAL');
        $first->assertJsonPath('data.birth_order.head_count', 3);

        // The next round, again on a blank sheet: no code to write, no second order.
        $second = $this->scan(null, [$this->liveRow($b, 'CS-G2C')])->assertStatus(201);
        $second->assertJsonPath('data.birth_order.season_order', 'joined');
        $second->assertJsonPath('data.birth_order.code', $first->json('data.birth_order.code'));
        $second->assertJsonPath('data.birth_order.resolved_head_count', 2);
        $this->assertSame($orders + 1, BirthOrder::count());
    }

    public function test_a_blank_sheet_of_two_services_is_refused_and_writes_nothing(): void
    {
        $a = $this->pregnantOf('CS-H1', $this->closedService());
        $b = $this->pregnantOf('CS-H2', $this->closedService());
        $orders = BirthOrder::count();

        $this->scan(null, [$this->liveRow($a, 'CS-H1C'), $this->liveRow($b, 'CS-H2C')])
            ->assertStatus(422)
            ->assertJsonPath('header_errors.0.code', 'MIXED_CALVING_SEASONS');

        $this->assertSame($orders, BirthOrder::count());
        $this->assertFalse(Caravan::where('identification', 'CS-H1C')->exists());

        // The row problems come with it, so the paper is corrected once.
        $this->scan(null, [$this->liveRow($a, 'CS-H1'), $this->liveRow($b, 'CS-H2C')])
            ->assertStatus(422)
            ->assertJsonPath('header_errors.0.code', 'MIXED_CALVING_SEASONS')
            ->assertJsonPath('row_errors.0.row_index', 0)
            ->assertJsonCount(1, 'row_errors');
    }

    public function test_a_blank_sheet_that_fails_leaves_no_season_order(): void
    {
        $a = $this->pregnantOf('CS-I1', $this->closedService());
        $orders = BirthOrder::count();

        // The calf tag is the mother's own: the sheet is refused, and the order it opened with it.
        $this->scan(null, [$this->liveRow($a, 'CS-I1')])->assertStatus(422);

        $this->assertSame($orders, BirthOrder::count());
    }

    /** @param list<array<string, mixed>> $animals */
    private function register(array $animals)
    {
        return $this->apiAs('POST', '/birth-orders/register', ['animals' => $animals]);
    }

    /** @return array<string, mixed> */
    private function live(Caravan $mother, string $calfTag): array
    {
        return ['caravan_id' => $mother->id, 'outcome' => 'LIVE', 'calf_identification' => $calfTag, 'calf_sex' => 'H', 'birth_date' => now()->toDateString()];
    }

    private function pregnantOf(string $tag, ServiceOrder $service, ?Batch $batch = null): Caravan
    {
        $cow = $this->pregnantFemale($tag, $batch);
        CaravanGestation::where('caravan_id', $cow->id)->where('is_current', true)->update(['service_order_id' => $service->id]);

        return $cow;
    }

    private function closedService(): ServiceOrder
    {
        $this->orderSequence++;

        $seeded = ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->breedingA->id,
            'code' => "SO-CS-{$this->orderSequence}",
            'status' => 'SUCCESS',
            'service_type' => 'single',
            'planned_start_date' => now()->subMonths(10)->toDateString(),
        ]);
        \App\Models\ServiceOrderBatch::forOrder($seeded, (int) $seeded->batch_id);

        return $seeded;
    }
}
