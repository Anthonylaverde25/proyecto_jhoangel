<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\Interfaces\IPaddockRepository;
use App\Models\BatchPaddockStay;
use Illuminate\Database\QueryException;

/**
 * Etapa 1.1: the paddock tables and the guard that keeps one open stay per batch (P26).
 */
class PaddockSchemaTest extends PaddockTestCase
{
    private function repository(): IPaddockRepository
    {
        return app(IPaddockRepository::class);
    }

    public function test_the_open_stay_is_the_batch_current_paddock(): void
    {
        $south = $this->paddock('Potrero Sur');
        $batch = $this->batch('Vientres 1');

        $this->repository()->openStay($this->company->id, $batch->id, $south->id, '2026-12-01', PaddockStaySource::MANUAL, null);

        $stay = $this->repository()->openStayOf($batch->id, $this->company->id);
        $this->assertNotNull($stay);
        $this->assertSame('Potrero Sur', $stay->paddockName);
        $this->assertSame('2026-12-01', $stay->enteredOn);
        $this->assertSame($south->id, (int) $batch->fresh()->currentStay->paddock_id);
    }

    public function test_the_database_refuses_a_second_open_stay_of_the_same_batch(): void
    {
        $batch = $this->batch('Vientres 1');
        $this->repository()->openStay($this->company->id, $batch->id, $this->paddock('Potrero Sur')->id, '2026-12-01', PaddockStaySource::MANUAL, null);

        $this->expectException(QueryException::class);
        $this->repository()->openStay($this->company->id, $batch->id, $this->paddock('Potrero Norte')->id, '2026-12-02', PaddockStaySource::MANUAL, null);
    }

    public function test_closed_stays_do_not_count_against_the_guard(): void
    {
        $batch = $this->batch('Vientres 1');
        $first = $this->repository()->openStay($this->company->id, $batch->id, $this->paddock('Potrero Sur')->id, '2026-12-01', PaddockStaySource::MANUAL, null);
        $this->repository()->closeStay($first->id, $this->company->id, '2026-12-05', PaddockStayExitSource::MOVED);
        $this->repository()->openStay($this->company->id, $batch->id, $this->paddock('Potrero Norte')->id, '2026-12-05', PaddockStaySource::MANUAL, null);

        $this->assertSame(2, BatchPaddockStay::where('batch_id', $batch->id)->count());
        $this->assertSame('Potrero Norte', $this->repository()->openStayOf($batch->id, $this->company->id)->paddockName);
    }

    public function test_reopening_a_stay_makes_it_current_again(): void
    {
        $batch = $this->batch('Novillos', 'OPERATIONAL', 'INVERNADA');
        $stay = $this->repository()->openStay($this->company->id, $batch->id, $this->paddock('Potrero Este')->id, '2026-12-01', PaddockStaySource::MANUAL, null);
        $this->repository()->closeStay($stay->id, $this->company->id, '2026-12-08', PaddockStayExitSource::BATCH_EMPTIED);

        $this->assertNull($this->repository()->openStayOf($batch->id, $this->company->id));
        $this->assertSame(PaddockStayExitSource::BATCH_EMPTIED, $this->repository()->lastStayOf($batch->id, $this->company->id)->exitSource);

        $this->repository()->reopenStay($stay->id, $this->company->id);

        $this->assertSame('2026-12-01', $this->repository()->openStayOf($batch->id, $this->company->id)->enteredOn);
    }

    public function test_an_empty_paddock_reports_the_day_it_was_left(): void
    {
        $north = $this->paddock('Potrero Norte');
        $south = $this->paddock('Potrero Sur');
        $batch = $this->batch('Vientres 1');
        $stay = $this->repository()->openStay($this->company->id, $batch->id, $north->id, '2026-11-01', PaddockStaySource::MANUAL, null);
        $this->repository()->closeStay($stay->id, $this->company->id, '2026-11-20', PaddockStayExitSource::MOVED);
        $this->repository()->openStay($this->company->id, $batch->id, $south->id, '2026-11-20', PaddockStaySource::MANUAL, null);

        $this->assertSame([$north->id => '2026-11-20'], $this->repository()->lastLeftOnByPaddock($this->company->id));
    }
}
