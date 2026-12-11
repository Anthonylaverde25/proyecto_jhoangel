<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\PaddockMoveReview;

/**
 * The place review of a move or a rotation, for its confirmation (screen and AI review mode): who
 * meets the bulls in the target paddock and what the user must answer for each. Null: nothing to ask.
 */
final class ReviewPaddockMovePlaceUseCase
{
    public function __construct(
        private readonly PaddockMoveReview $review,
    ) {
    }

    /**
     * @param list<int> $movingBatchIds
     * @param list<int> $includedBatchIds batches already added in the review: their unfit females are asked about
     * @return array<string, mixed>|null
     */
    public function __invoke(array $movingBatchIds, ?int $toPaddockId, string $date, int $companyId, ?bool $bullsGo, array $includedBatchIds = [], ?int $joinOrderId = null): ?array
    {
        $read = $this->review->read($movingBatchIds, $toPaddockId, $date, $companyId, $bullsGo, $includedBatchIds, $joinOrderId);

        return $read === null ? null : [
            'order' => ['id' => $read['order_id'], 'code' => $read['code']],
            'paddock' => ['id' => $read['paddock_id'], 'name' => $read['paddock_name']],
            'groups' => array_map(static fn ($group): array => $group->toArray(), $read['groups']),
        ];
    }
}
