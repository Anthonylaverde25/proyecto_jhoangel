<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\PaddockMoveReview;
use App\Application\Services\ServiceOutcomeDescriber;
use App\Core\ValueObjects\Place\PlaceDecision;

/**
 * The place review of a move or a rotation, for its confirmation (screen and AI review mode): who
 * meets the bulls in the target paddock and what the user must answer for each. Null: nothing to ask.
 */
final class ReviewPaddockMovePlaceUseCase
{
    public function __construct(
        private readonly PaddockMoveReview $review,
        private readonly ServiceOutcomeDescriber $describer,
    ) {
    }

    /**
     * @param list<int> $movingBatchIds
     * @param list<PlaceDecision> $decisions the answers given so far
     * @return array<string, mixed>|null
     */
    public function __invoke(array $movingBatchIds, ?int $toPaddockId, string $date, int $companyId, ?bool $bullsGo, array $decisions = [], ?int $joinOrderId = null): ?array
    {
        $review = $this->review->read($movingBatchIds, $toPaddockId, $date, $companyId, $bullsGo, $decisions, $joinOrderId);

        return $review === null ? null : [
            'order' => ['id' => $review['order_id'], 'code' => $review['code']],
            'paddock' => ['id' => $review['paddock_id'], 'name' => $review['read']['snapshot']->paddockName],
            ...$this->describer->describe($review['read'], $decisions, $review['bulls'], $companyId, $review['code']),
        ];
    }
}
