<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Batch;
use App\Models\ServiceOrder;

/**
 * Heifers are served where they are raised: a Recría batch can be chosen for a service in every path
 * (start, plan, registration, continuation); an Invernada one cannot.
 */
class ServiceOnGrowingBatchTest extends ServiceFieldTestCase
{
    public function test_a_growing_batch_starts_a_service_and_its_heifers_are_fit(): void
    {
        $heifers = $this->batch('Vaquillonas 1', $this->recria, $this->paddock('Norte'), 3);

        $review = $this->apiAs('GET', '/service-orders/start-review?' . http_build_query(['batch_id' => $heifers->id, 'start_date' => $this->day(-30), 'male_caravan_ids' => [$this->bull(self::BULL_1)->id]]))->assertOk();
        $this->assertSame([], collect($review->json('place.groups'))->where('severity', 'DECIDE')->values()->all());

        $orderId = (int) $this->start($heifers)->assertStatus(201)->json('id');

        $this->assertSame('CHOSEN', $this->row($orderId, $heifers)->entry_kind);
        $this->assertSame(['CHOSEN' => 3], $this->femalesByKind($orderId));
        $this->assertSame($this->recria, (int) $heifers->fresh()->activity_id);
    }

    public function test_a_growing_batch_is_planned_and_registered(): void
    {
        $planned = $this->batch('Vaquillonas 2', $this->recria, null, 2);
        $this->assertSame('PLANNED', $this->statusOf($this->plan($planned)));

        $past = $this->batch('Vaquillonas 3', $this->recria, null, 2);
        $response = $this->register($past)->assertSuccessful();
        $this->assertSame(1, ServiceOrder::where('status', 'BULLS_WITHDRAWN')->count(), json_encode($response->json()));
    }

    public function test_a_fattening_batch_is_refused_in_every_path(): void
    {
        $steers = $this->batch('Invernada 1', $this->invernada, null, 2);

        $this->assertStringContainsString('es de Invernada', (string) $this->start($steers)->assertStatus(422)->json('message'));
        $this->assertStringContainsString('es de Invernada', json_encode($this->register($steers)->assertStatus(422)->json(), JSON_UNESCAPED_UNICODE));
        $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => $this->day(20),
            'lots' => [['batch_id' => $steers->id, 'male_caravan_ids' => [$this->bull(self::BULL_1)->id]]],
        ])->assertStatus(422);
        $this->assertSame(0, ServiceOrder::count());
    }

    public function test_the_batch_tells_how_many_females_could_start_a_service(): void
    {
        $heifers = $this->batch('Vaquillonas 1', $this->recria, null, 3);
        $steers = $this->batch('Novillos', $this->invernada);

        $list = collect($this->apiAs('GET', '/batches')->assertOk()->json('data') ?? $this->apiAs('GET', '/batches')->json())->keyBy('id');
        $this->assertSame(3, $list[$heifers->id]['serviceable_females_count']);
        $this->assertSame(0, $list[$steers->id]['serviceable_females_count']);
    }

    private function register(Batch $batch): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', '/service-orders/register', [
            'service_method' => 'NATURAL',
            'start_date' => $this->day(-90),
            'end_date' => $this->day(-40),
            'lots' => [[
                'batch_id' => $batch->id,
                'female_caravan_ids' => $this->femaleIds($batch),
                'bulls' => [[
                    'male_caravan_id' => $this->bull(self::BULL_2)->id,
                    'origin_batch_id' => $this->torada->id,
                    'joined_at' => $this->day(-90),
                    'retired_at' => $this->day(-40),
                    'destination_batch_id' => $this->torada->id,
                ]],
            ]],
        ]);
    }
}
