<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Models\BatchPaddockStay;
use App\Models\DeathCause;

/** A batch left without animals leaves its paddock; one that receives them again is asked where it goes (P7). */
class PaddockEmptyingTest extends PaddockTestCase
{
    public function test_the_last_death_closes_the_stay_on_the_death_date(): void
    {
        $este = $this->paddock('Este');
        $batch = $this->batch('Novillos', 'OPERATIONAL', 'RECRIA');
        $a = $this->animal('N-1', $batch, 'NOVILLO', 'M');
        $b = $this->animal('N-2', $batch, 'NOVILLO', 'M');
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $este->id, 'date' => now()->subDays(20)->toDateString()])->assertOk();
        $cause = DeathCause::where('company_id', $this->company->id)->firstOrFail();

        $this->api('POST', '/caravans/deaths', ['caravan_ids' => [$a->id], 'death_date' => now()->subDays(5)->toDateString(), 'death_cause_id' => $cause->id])->assertSuccessful();
        $this->assertNull(BatchPaddockStay::where('batch_id', $batch->id)->first()->left_on);

        $this->api('POST', '/caravans/deaths', ['caravan_ids' => [$b->id], 'death_date' => now()->subDays(2)->toDateString(), 'death_cause_id' => $cause->id])->assertSuccessful();
        $stay = BatchPaddockStay::where('batch_id', $batch->id)->first();
        $this->assertSame(now()->subDays(2)->toDateString(), $stay->left_on->format('Y-m-d'));
        $this->assertSame('BATCH_EMPTIED', $stay->exit_source);
    }

    public function test_a_total_transfer_empties_the_batch_and_a_partial_one_does_not(): void
    {
        $sur = $this->paddock('Sur');
        $source = $this->batch('Vientres 1');
        $target = $this->batch('Vientres 2');
        $cows = [$this->animal('V-1', $source), $this->animal('V-2', $source), $this->animal('V-3', $source)];
        $this->api('POST', "/batches/{$source->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(10)->toDateString()])->assertOk();

        $this->api('POST', '/caravans/bulk-transfer', ['caravan_ids' => [$cows[0]->id], 'target_batch_id' => $target->id])->assertOk();
        $this->assertNull(BatchPaddockStay::where('batch_id', $source->id)->first()->left_on);

        $this->api('POST', '/caravans/bulk-transfer', ['caravan_ids' => [$cows[1]->id, $cows[2]->id], 'target_batch_id' => $target->id])->assertOk();
        $stay = BatchPaddockStay::where('batch_id', $source->id)->first();
        $this->assertSame(now()->toDateString(), $stay->left_on->format('Y-m-d'));
        $this->assertSame('BATCH_EMPTIED', $stay->exit_source);
    }

    public function test_the_forecast_says_who_is_left_empty_and_who_has_no_paddock(): void
    {
        $sur = $this->paddock('Sur');
        $norte = $this->paddock('Norte');
        $source = $this->batch('Vientres 1');
        $target = $this->batch('Vientres 2');
        $cows = [$this->animal('V-1', $source), $this->animal('V-2', $source)];
        $this->api('POST', "/batches/{$source->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(10)->toDateString()])->assertOk();
        $this->api('POST', "/batches/{$target->id}/paddock-move", ['paddock_id' => $norte->id, 'date' => now()->subDays(10)->toDateString()])->assertOk();
        $this->api('POST', "/batches/{$target->id}/paddock-move", ['paddock_id' => null, 'date' => now()->subDays(3)->toDateString()])->assertOk();

        $this->api('POST', '/paddocks/movement-forecast', ['caravan_ids' => [$cows[0]->id], 'destination_batch_ids' => [$target->id]])
            ->assertOk()
            ->assertJsonPath('notices', [])
            ->assertJsonPath('prompts.0.last_paddock.name', 'Norte');

        $this->api('POST', '/paddocks/movement-forecast', ['caravan_ids' => [$cows[0]->id, $cows[1]->id], 'destination_batch_ids' => [$target->id]])
            ->assertOk()
            ->assertJsonPath('notices.0.message', 'Vientres 1 queda vacío y deja Sur.');
    }

    public function test_an_empty_batch_that_receives_animals_goes_where_the_operator_says_or_nowhere(): void
    {
        $sur = $this->paddock('Sur');
        $source = $this->batch('Vientres 1');
        $target = $this->batch('Vientres 2');
        $cow = $this->animal('V-1', $source);

        $this->api('POST', '/caravans/bulk-transfer', ['caravan_ids' => [$cow->id], 'target_batch_id' => $target->id])->assertOk();
        // Without a choice the batch stays in no paddock: nothing stopped the transfer.
        $this->assertSame(0, BatchPaddockStay::where('batch_id', $target->id)->count());

        $this->api('POST', "/batches/{$target->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString(), 'source' => 'BATCH_REFILLED'])->assertOk();
        $this->assertSame('BATCH_REFILLED', BatchPaddockStay::where('batch_id', $target->id)->first()->source);

        $this->api('POST', "/batches/{$target->id}/paddock-move", ['paddock_id' => null, 'date' => now()->toDateString(), 'source' => 'AI'])
            ->assertStatus(422)->assertJsonValidationErrors(['source']);
    }
}
