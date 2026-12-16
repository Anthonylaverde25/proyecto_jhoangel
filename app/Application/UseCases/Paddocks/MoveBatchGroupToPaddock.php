<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\ServiceOrderPaddockFollower;
use App\Core\Enums\PaddockStaySource;
use App\Core\ValueObjects\PaddockMovePreview;

/**
 * Writes the planned moves of several batches that go together to one paddock (a rotation, or loose
 * batches brought in) and lets the services follow them once. Callers own the transaction.
 */
final class MoveBatchGroupToPaddock
{
    public function __construct(
        private readonly MoveBatchToPaddockUseCase $move,
        private readonly ServiceOrderPaddockFollower $follower,
    ) {
    }

    /**
     * @param list<PaddockMovePreview> $moves
     * @param list<int> $reviewedBatchIds batches answered in the move's place review (PaddockMoveReview)
     * @param list<int>|null $bullIdsGoing
     */
    public function __invoke(
        array $moves,
        int $toPaddockId,
        int $companyId,
        ?int $userId,
        PaddockStaySource $source,
        ?bool $bullsGo,
        array $reviewedBatchIds,
        ?int $joinOrderId,
        ?array $bullIdsGoing,
    ): void {
        if ($moves === []) {
            return;
        }

        MoveBatchToPaddockUseCase::requireJoinChoice($moves);
        foreach ($moves as $move) {
            $this->move->apply($move, $companyId, $userId, $source);
        }
        $this->follower->afterMove(
            array_map(static fn (PaddockMovePreview $move): int => $move->batch->id, $moves),
            $toPaddockId,
            $moves[0]->date,
            $companyId,
            $userId,
            $source,
            $bullsGo,
            $reviewedBatchIds,
            $joinOrderId,
            $bullIdsGoing
        );
    }
}
