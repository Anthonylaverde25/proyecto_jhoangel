<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\ServiceEntryAnswers;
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
     * @param list<int>|null $bullIdsGoing
     */
    public function __invoke(
        array $moves,
        int $toPaddockId,
        int $companyId,
        ?int $userId,
        PaddockStaySource $source,
        ?bool $bullsGo,
        ServiceEntryAnswers $answers,
        ?int $joinOrderId,
        ?array $bullIdsGoing,
        ?bool $sameDayTogether = null,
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
            $answers,
            $joinOrderId,
            $bullIdsGoing,
            $sameDayTogether
        );
    }
}
