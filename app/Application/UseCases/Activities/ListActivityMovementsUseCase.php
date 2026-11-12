<?php

declare(strict_types=1);

namespace App\Application\UseCases\Activities;

use App\Core\Interfaces\IActivityMovementReader;
use App\Core\ValueObjects\ActivityMovementCriteria;

/**
 * The animals moved between batches and activities, one row each: the base the assistant and the
 * MCP group by activity, category or period ("what went from Cría to Recría in October").
 */
final class ListActivityMovementsUseCase
{
    public function __construct(private readonly IActivityMovementReader $reader)
    {
    }

    /** @return list<array<string, mixed>> */
    public function __invoke(ActivityMovementCriteria $criteria): array
    {
        return $this->reader->movements($criteria);
    }
}
