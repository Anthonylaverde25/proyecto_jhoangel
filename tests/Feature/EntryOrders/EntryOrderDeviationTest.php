<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\EntryOrderDeviation;

/**
 * What an order did differently from its plan: caravans of a reception that entered another batch
 * than the plan in force said, or the plan changed after the purchase. Never a block; written down
 * with its reason, and reviewed by whoever planned.
 */
class EntryOrderDeviationTest extends EntryOrderTestCase
{
    /**
     * Four steers, all planned to one own batch.
     *
     * @return array<string, mixed>
     */
    private function plannedTo(int $batchId): array
    {
        return $this->apiAs('POST', '/entry-orders', [
            ...$this->troop([
                'sex_composition' => 'MALE',
                'male_count' => null,
                'female_count' => null,
                'auction_number' => null,
                'destinations' => [$this->destination(1, $batchId)],
            ]),
            'confirm' => true,
        ])->assertCreated()->json('order');
    }

    public function test_caravans_sent_elsewhere_than_planned_leave_a_deviation(): void
    {
        $planned = $this->ownBatch('Rodeo Cría Norte');
        $other = $this->ownBatch('Vaquillonas 1er Servicio');
        $order = $this->loadDte($this->plannedTo($planned->id)['id'], 4);

        // Only this reception: each caravan names its batch, the plan is kept.
        $response = $this->receive($order['id'], [
            'dte_id' => $order['dtes'][0]['id'],
            'animals' => [
                ['caravana' => 'EO-DV-1', 'breed_position' => 1, 'batch_id' => $other->id],
                ['caravana' => 'EO-DV-2', 'breed_position' => 1, 'batch_id' => $other->id],
                ['caravana' => 'EO-DV-3', 'breed_position' => 1, 'batch_id' => $planned->id],
            ],
            'destination_reason' => 'Lote lleno',
        ])->assertOk();

        $after = $response->json('order');
        $this->assertSame(1, $after['open_deviations_count']);
        $this->assertSame([$planned->id], array_column(array_column($after['destinations'], 'batch'), 'id'));

        $deviation = $after['deviations'][0];
        $this->assertSame('DESTINATION', $deviation['kind']);
        $this->assertSame('Rodeo Cría Norte', $deviation['planned']);
        $this->assertSame('Vaquillonas 1er Servicio', $deviation['actual']);
        $this->assertSame(2, $deviation['head_count']);
        $this->assertSame(['EO-DV-1', 'EO-DV-2'], $deviation['caravans']);
        $this->assertSame('Lote lleno', $deviation['reason']);
        $this->assertNotNull($deviation['dte_number']);
        $this->assertContains('DESTINATION_DEVIATION', array_column($response->json('warnings'), 'code'));

        // Reviewed by whoever planned: nothing moves.
        $reviewed = $this->apiAs('POST', "/entry-orders/{$order['id']}/deviations/{$deviation['id']}/review", ['note' => 'Visto'])
            ->assertOk()
            ->json();
        $this->assertSame(0, $reviewed['open_deviations_count']);
        $this->assertSame('Visto', $reviewed['deviations'][0]['review_note']);

        $this->apiAs('POST', "/entry-orders/{$order['id']}/deviations/{$deviation['id']}/review", [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEVIATION_ALREADY_REVIEWED');
    }

    public function test_following_the_plan_leaves_none(): void
    {
        $planned = $this->ownBatch('Rodeo Cría Norte');
        $order = $this->loadDte($this->plannedTo($planned->id)['id'], 2);

        $after = $this->receiveOn($order, $this->animals('DN', 2));

        $this->assertSame([], $after['deviations']);
        $this->assertSame(0, EntryOrderDeviation::count());
    }

    public function test_changing_the_plan_at_the_reception_records_it_and_its_caravans(): void
    {
        $planned = $this->ownBatch('Rodeo Cría Norte');
        $other = $this->ownBatch('Invernada');
        $order = $this->loadDte($this->plannedTo($planned->id)['id'], 2);

        // From now on: the reception rewrites the plan.
        $after = $this->receiveOn($order, $this->animals('DP', 2), 0, [
            'destinations' => [$this->destination(1, $other->id)],
            'destination_reason' => 'Sanidad',
        ]);

        $kinds = array_column($after['deviations'], 'kind');
        sort($kinds);
        $this->assertSame(['DESTINATION', 'PLAN'], $kinds);

        $plan = collect($after['deviations'])->firstWhere('kind', 'PLAN');
        $this->assertSame('Ternero → Rodeo Cría Norte', $plan['planned']);
        $this->assertSame('Ternero → Invernada', $plan['actual']);
        $this->assertSame('Sanidad', $plan['reason']);
        $this->assertSame(2, collect($after['deviations'])->firstWhere('kind', 'DESTINATION')['head_count']);
    }

    public function test_the_first_destination_of_an_order_without_one_is_its_plan_not_a_deviation(): void
    {
        $batch = $this->ownBatch('Recría Macho');
        $order = $this->createOrder(['sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null, 'auction_number' => null])
            ->assertCreated()
            ->json('order');
        $order = $this->loadDte($order['id'], 2);

        // "Definir al recibir": the reception (a hand-written one or a scanned ING-03) says where they go.
        $after = $this->receiveOn($order, $this->animals('DF', 2), 0, ['destinations' => [$this->destination(1, $batch->id)]]);

        $this->assertSame([], $after['deviations']);
        $this->assertSame(0, EntryOrderDeviation::count());
        $this->assertSame([$batch->id], array_map(fn (array $rule) => $rule['batch']['id'], $after['destinations']));
        $this->assertNull($after['batch']);
    }

    public function test_editing_the_distribution_of_a_confirmed_order_records_it_and_a_draft_does_not(): void
    {
        $planned = $this->ownBatch('Rodeo Cría Norte');
        $other = $this->ownBatch('Invernada');
        $order = $this->plannedTo($planned->id);

        $after = $this->apiAs('PUT', "/entry-orders/{$order['id']}/destinations", [
            'destinations' => [$this->destination(1, $other->id)],
            'reason' => 'Error del plan',
        ])->assertOk()->json('order');

        $this->assertSame(['PLAN'], array_column($after['deviations'], 'kind'));
        $this->assertSame('Error del plan', $after['deviations'][0]['reason']);

        $draft = $this->apiAs('POST', '/entry-orders', [...$this->troop(['destinations' => [$this->destination(1, $planned->id)]]), 'confirm' => false])
            ->assertCreated()
            ->json('order');
        $this->apiAs('PUT', "/entry-orders/{$draft['id']}/destinations", ['destinations' => [$this->destination(1, $other->id)]])
            ->assertOk()
            ->assertJsonPath('order.deviations', []);
    }
}
