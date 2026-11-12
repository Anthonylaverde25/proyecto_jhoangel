<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\ActivityMovementCriteria;

/**
 * Read model of the animals moved between batches: one flat row per TRANSFER or WEANING movement
 * whose origin and destination are two different batches of the company, with the activity of each
 * side, the order behind it, the category before and after, and the last known weight.
 *
 * The category is read from the category history when the movement left a change there; otherwise
 * the row says on what basis it is given (declared by the order, unchanged, or not recorded). It is
 * never deduced from the free text of the movement.
 */
interface IActivityMovementReader
{
    /** @return list<array<string, mixed>> */
    public function movements(ActivityMovementCriteria $criteria): array;
}
