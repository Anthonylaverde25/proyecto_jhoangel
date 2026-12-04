<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\Services\PostpartumRestReview;
use App\Core\Enums\ServiceMethod;
use App\Core\Interfaces\ICaravanRepository;

/**
 * For the screens that start or plan a service: the females of the chosen batches that would enter
 * without the recommended rest after calving, so the sheet flags them before it is confirmed.
 */
final class ReviewPostpartumRestUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravans,
        private readonly PostpartumRestReview $review
    ) {
    }

    /**
     * @param int[] $batchIds
     * @return array{rest_days: int, females: list<array<string, mixed>>}
     */
    public function __invoke(array $batchIds, ServiceMethod $method, string $startDate, ?string $endDate): array
    {
        $femaleIds = [];
        foreach (array_unique($batchIds) as $batchId) {
            array_push($femaleIds, ...$this->caravans->findServiceableFemaleIdsInBatch((int) $batchId));
        }

        return [
            'rest_days' => $this->review->restDays(),
            'females' => PostpartumRestReview::toArray($this->review->review($femaleIds, $method, $startDate, $endDate)),
        ];
    }
}
