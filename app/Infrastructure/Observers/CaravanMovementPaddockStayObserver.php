<?php

declare(strict_types=1);

namespace App\Infrastructure\Observers;

use App\Application\Services\EmptiedBatchPaddockCloser;
use App\Models\CaravanMovement;

/**
 * Every path that moves an animal records its movement through Eloquent: the batch it leaves is
 * checked once the transaction commits, and leaves its paddock if no animal is left (P7).
 */
final class CaravanMovementPaddockStayObserver
{
    public function __construct(
        private readonly EmptiedBatchPaddockCloser $closer,
    ) {
    }

    public function created(CaravanMovement $movement): void
    {
        if ($movement->from_batch_id === null || $movement->from_batch_id === $movement->to_batch_id) {
            return;
        }

        $date = $movement->movement_date instanceof \DateTimeInterface
            ? $movement->movement_date->format('Y-m-d')
            : substr((string) ($movement->movement_date ?? now()->toDateString()), 0, 10);

        $this->closer->batchLostAnimals((int) $movement->from_batch_id, (int) $movement->company_id, $date);
    }
}
