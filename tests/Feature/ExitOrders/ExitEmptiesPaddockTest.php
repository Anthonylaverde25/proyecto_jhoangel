<?php

declare(strict_types=1);

namespace Tests\Feature\ExitOrders;

use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Paddock;

/** A sale that takes the last animals of a batch closes its paddock stay on the exit date (P7). */
class ExitEmptiesPaddockTest extends ExitOrderTestCase
{
    public function test_selling_the_whole_batch_leaves_its_paddock(): void
    {
        $batch = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Novillos',
            'activity_id' => $this->breedingA->activity_id,
            'batch_type_id' => $this->breedingA->batch_type_id,
            'is_active' => true,
        ]);
        $steer = $this->steer('EX-P1', $batch);
        $paddock = Paddock::create(['company_id' => $this->company->id, 'name' => 'Este', 'kind' => 'PASTURE', 'is_active' => true]);
        BatchPaddockStay::create([
            'company_id' => $this->company->id,
            'batch_id' => $batch->id,
            'paddock_id' => $paddock->id,
            'entered_on' => now()->subDays(30)->toDateString(),
            'source' => 'MANUAL',
        ]);

        $this->registerExit([$this->line($steer)], ['exit_date' => now()->subDay()->toDateString()])->assertSuccessful();

        $stay = BatchPaddockStay::where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame(now()->subDay()->toDateString(), $stay->left_on?->format('Y-m-d'));
        $this->assertSame('BATCH_EMPTIED', $stay->exit_source);
    }
}
