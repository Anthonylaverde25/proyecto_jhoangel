<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Batch;
use App\Models\BatchWeight;
use App\Models\Caravan;

/**
 * A troop that arrived days ago and is loaded today: everything it leaves behind carries the day it
 * arrived, and the batch's curve shows it on that day without pulling in what came after.
 */
class BackdatedEntryTest extends EntryOrderTestCase
{
    private function point(Batch $batch, string $date, int $heads, float $total): void
    {
        BatchWeight::create([
            'batch_id' => $batch->id,
            'weight' => $total / $heads,
            'total_weight' => $total,
            'caravans_count' => $heads,
            'weighed_count' => $heads,
            'type' => 'MOVEMENT_IN',
            'weighing_date' => $date,
        ]);
    }

    private function registerInto(Batch $batch, string $enteredAt): void
    {
        $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop([
                'head_count' => 2,
                'sex_composition' => 'MALE',
                'male_count' => null,
                'female_count' => null,
                'auction_number' => null,
                'purchase_date' => $enteredAt,
                'destinations' => [$this->destination(1, $batch->id)],
            ]),
            'dte' => $this->registerDte(
                [...$this->animals('BD', 1, 'M', 1, 200), ...$this->animals('BN', 1, 'M', 1, null)],
                ['entered_at' => $enteredAt, 'dte_date' => $enteredAt]
            ),
        ])->assertCreated();
    }

    public function test_the_caravans_join_the_batch_on_the_day_they_arrived(): void
    {
        $own = $this->ownBatch('Invernada');
        $arrived = now()->subDays(5)->toDateString();

        $this->registerInto($own, $arrived);

        $this->assertSame($arrived, Caravan::where('identification', 'EO-BD-1')->firstOrFail()->batch_assigned_at->toDateString());
    }

    public function test_a_late_loaded_arrival_is_added_to_the_curve_on_its_day(): void
    {
        $own = $this->ownBatch('Invernada');
        $before = now()->subDays(10)->toDateString();
        $arrived = now()->subDays(5)->toDateString();
        $later = now()->subDay()->toDateString();

        // 10 head on day -10, and 5 more that came on day -1 (15 head, 5000 kg).
        $this->point($own, $before, 10, 3000.0);
        $this->point($own, $later, 15, 5000.0);

        $this->registerInto($own, $arrived);

        $series = fn (string $date) => BatchWeight::where('batch_id', $own->id)->whereDate('weighing_date', $date)->get();

        // The picture before the arrival is not touched.
        $this->assertSame(10, (int) $series($before)->sole()->caravans_count);

        // Day -5: the 10 head of then plus the 2 that arrived (one weighed at 200 kg).
        $arrival = $series($arrived)->sole();
        $this->assertSame('MOVEMENT_IN', $arrival->type);
        $this->assertSame(12, (int) $arrival->caravans_count);
        $this->assertSame(11, (int) $arrival->weighed_count);
        $this->assertEqualsWithDelta(3200.0, (float) $arrival->total_weight, 0.01);
        $this->assertEqualsWithDelta(290.91, (float) $arrival->weight, 0.01);

        // Day -1 counts them too: they were already in the batch.
        $after = $series($later)->sole();
        $this->assertSame(17, (int) $after->caravans_count);
        $this->assertSame(16, (int) $after->weighed_count);
        $this->assertEqualsWithDelta(5200.0, (float) $after->total_weight, 0.01);
        $this->assertEqualsWithDelta(325.0, (float) $after->weight, 0.01);
    }
}
