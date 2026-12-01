<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

/**
 * GET /calving-progress: who is still to calve by batch (overdue, due soon, waiting), the calvings
 * of the period with their outcome, and the calves still untagged.
 */
class CalvingProgressTest extends BirthOrderTestCase
{
    public function test_pending_calvings_are_classified_by_their_due_date(): void
    {
        $overdue = $this->pregnantFemale('CP-V1', dueInDays: -3);
        $this->pregnantFemale('CP-P1', dueInDays: 20);
        $this->pregnantFemale('CP-E1', dueInDays: 120);
        $this->pregnantFemale('CP-B1', $this->breedingB, dueInDays: 10);

        $response = $this->apiAs('GET', "/calving-progress?batch_id={$this->breedingA->id}")->assertOk();

        $batch = $response->json('data.batches.0');
        $this->assertSame('Rodeo Cría A BO', $batch['batch_name']);
        $this->assertSame([3, 1, 1, 1], [$batch['pending'], $batch['overdue'], $batch['due_soon'], $batch['waiting']]);
        $this->assertSame(now()->addDays(20)->toDateString(), $batch['next_due_date']);
        $this->assertCount(1, $response->json('data.batches'));

        $row = collect($response->json('data.pending'))->firstWhere('caravan_id', $overdue->id);
        $this->assertSame('OVERDUE', $row['status']);
        $this->assertSame(-3, $row['days_to_due']);
    }

    public function test_calvings_of_the_period_count_by_outcome_and_untagged_calves_by_batch(): void
    {
        $a = $this->pregnantFemale('CP-L1');
        $b = $this->pregnantFemale('CP-L2');
        $c = $this->pregnantFemale('CP-L3');
        $this->pregnantFemale('CP-L4', dueInDays: 30);

        $this->apiAs('POST', '/birth-orders/register', ['animals' => [
            ['caravan_id' => $a->id, 'outcome' => 'LIVE', 'calf_sex' => 'H', 'birth_date' => now()->toDateString()],
            ['caravan_id' => $b->id, 'outcome' => 'LIVE', 'calf_sex' => 'M', 'calf_identification' => 'CP-L2C', 'birth_date' => now()->toDateString()],
            ['caravan_id' => $c->id, 'outcome' => 'STILLBORN', 'birth_date' => now()->toDateString()],
        ]])->assertStatus(201);

        $response = $this->apiAs('GET', "/calving-progress?batch_id={$this->breedingA->id}")->assertOk();

        $batch = $response->json('data.batches.0');
        $this->assertSame([1, 3, 2, 1], [$batch['pending'], $batch['calved'], $batch['live'], $batch['stillborn']]);
        $this->assertSame([1, 1], [$batch['males'], $batch['females']]);
        // Only the female calf was born without her tag.
        $this->assertSame(1, $batch['untagged_calves']);
        $this->assertSame('Cría de CP-L1 ♀', $response->json('data.untagged_calves.0.label'));
        $this->assertSame('STILLBORN', collect($response->json('data.calvings'))->firstWhere('mother_id', $c->id)['outcome']);

        // Outside the period nothing is counted as calved.
        $this->apiAs('GET', "/calving-progress?batch_id={$this->breedingA->id}&from=2020-01-01&to=2020-12-31")
            ->assertOk()
            ->assertJsonPath('data.totals.calved', 0)
            ->assertJsonPath('data.totals.pending', 1);
    }
}
