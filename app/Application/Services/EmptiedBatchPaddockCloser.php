<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\PaddockStayExitSource;
use App\Core\Interfaces\IPaddockRepository;
use Illuminate\Support\Facades\DB;

/**
 * A batch left without animals leaves its paddock (P7): its open stay closes on the date of the
 * movement that emptied it, with exit source BATCH_EMPTIED. The check runs once per batch after
 * the transaction commits, when every animal of the operation has already moved.
 */
final class EmptiedBatchPaddockCloser
{
    /** @var array<int, array{company_id: int, date: string}> batches waiting for the commit */
    private array $pending = [];

    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    public function batchLostAnimals(int $batchId, int $companyId, string $date): void
    {
        if (isset($this->pending[$batchId])) {
            $this->pending[$batchId]['date'] = max($this->pending[$batchId]['date'], $date);

            return;
        }

        $this->pending[$batchId] = ['company_id' => $companyId, 'date' => $date];
        DB::afterCommit(fn () => $this->check($batchId));
    }

    private function check(int $batchId): void
    {
        $pending = $this->pending[$batchId] ?? null;
        unset($this->pending[$batchId]);
        if ($pending === null || $this->paddocks->caravanCount($batchId) > 0) {
            return;
        }

        $stay = $this->paddocks->openStayOf($batchId, $pending['company_id']);
        if ($stay === null) {
            return;
        }

        // A movement dated before the batch entered the paddock closes it the day it entered.
        $this->paddocks->closeStay($stay->id, $pending['company_id'], max($pending['date'], $stay->enteredOn), PaddockStayExitSource::BATCH_EMPTIED);
    }
}
