<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\ServiceOrderPaddockFollower;
use App\Core\Enums\PaddockStaySource;
use App\Core\ValueObjects\PaddockMovePreview;
use Illuminate\Support\Facades\DB;

/**
 * Rotates a paddock (P21): the chosen batches move together, with the same date, in one transaction.
 * The service order in the paddock moves with them, without cutting the exposure, unless the
 * bulls are said to stay.
 */
final class RotatePaddockUseCase
{
    public function __construct(
        private readonly PreviewPaddockRotationUseCase $preview,
        private readonly MoveBatchToPaddockUseCase $move,
        private readonly ServiceOrderPaddockFollower $follower,
    ) {
    }

    /**
     * @param list<int>|null $batchIds
     * @param list<int> $reviewedBatchIds batches answered in the move's place review (PaddockMoveReview)
     * @return list<PaddockMovePreview>
     */
    public function __invoke(
        int $fromPaddockId,
        int $toPaddockId,
        ?array $batchIds,
        string $date,
        int $companyId,
        ?int $userId,
        PaddockStaySource $source = PaddockStaySource::PADDOCK_ROTATION,
        ?bool $bullsGo = null,
        array $reviewedBatchIds = [],
        ?int $joinOrderId = null,
        ?array $bullIdsGoing = null,
    ): array {
        return DB::transaction(function () use ($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId, $userId, $source, $bullsGo, $reviewedBatchIds, $joinOrderId, $bullIdsGoing) {
            $moves = ($this->preview)($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId, $joinOrderId);
            MoveBatchToPaddockUseCase::requireJoinChoice($moves);
            foreach ($moves as $move) {
                $this->move->apply($move, $companyId, $userId, $source);
            }
            if ($moves !== []) {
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

            return $moves;
        });
    }
}
