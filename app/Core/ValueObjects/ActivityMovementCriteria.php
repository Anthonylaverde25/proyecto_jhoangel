<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * Filters of the animals moved from one batch to another (transfers and weanings) or whose whole
 * batch became Cría (stage change). Dates are the movement's own; activities are the ones the
 * batches had that day. Category matches the category before or after the movement.
 */
final readonly class ActivityMovementCriteria
{
    public const KIND_TRANSFER = 'TRANSFER';
    public const KIND_WEANING = 'WEANING';
    public const KIND_STAGE_CHANGE = 'STAGE_CHANGE';

    public function __construct(
        public int $companyId,
        public ?string $from = null,
        public ?string $to = null,
        public ?int $fromActivityId = null,
        public ?int $toActivityId = null,
        // Either side of the movement: the batch the animal left or the one it reached.
        public ?int $batchId = null,
        public ?int $categoryId = null,
        public ?string $sex = null,
        public ?string $orderCode = null,
        public ?string $kind = null,
        public ?int $caravanId = null,
        // true: only movements that change activity; false: only within one activity; null: both.
        public ?bool $changesActivity = null,
    ) {
    }
}
