<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\PaddockMoveReview;
use App\Application\Services\ServiceEntryAnswers;
use App\Core\Enums\PaddockStaySource;
use App\Core\ValueObjects\PaddockMovePreview;
use App\Core\ValueObjects\Place\PlaceDecision;
use Illuminate\Support\Facades\DB;

/**
 * Brings batches that are in no paddock into one, all or none, with the same place review as a
 * move: if bulls are loose there, what it asks has to be answered before anything is written.
 */
final class BringBatchesToPaddockUseCase
{
    public function __construct(
        private readonly PaddockMoveReview $review,
        private readonly PreviewBringBatchesToPaddockUseCase $preview,
        private readonly MoveBatchGroupToPaddock $moveGroup,
    ) {
    }

    /**
     * @param list<int> $batchIds
     * @param list<PlaceDecision> $decisions
     * @param list<int>|null $bullIdsGoing
     * @return list<PaddockMovePreview>
     */
    public function __invoke(
        int $toPaddockId,
        array $batchIds,
        string $date,
        int $companyId,
        ?int $userId,
        ?bool $bullsGo,
        array $decisions,
        ?int $joinOrderId = null,
        ?array $bullIdsGoing = null,
        ?bool $sameDayTogether = null,
    ): array {
        return DB::transaction(function () use ($toPaddockId, $batchIds, $date, $companyId, $userId, $bullsGo, $decisions, $joinOrderId, $bullIdsGoing, $sameDayTogether): array {
            $source = PaddockStaySource::MANUAL;
            $moves = ($this->preview)($toPaddockId, $batchIds, $date, $companyId, $joinOrderId);
            MoveBatchToPaddockUseCase::requireJoinChoice($moves);

            $moving = array_map(static fn (PaddockMovePreview $move): int => $move->batch->id, $moves);
            $settled = $this->review->settle($moving, $toPaddockId, $date, $companyId, $bullsGo, $decisions, $joinOrderId);
            if ($settled !== null) {
                $this->review->carryOut($settled['plan'], $date, $companyId, $userId, $source);
                // Females set aside and batches moved out change who is in the paddock.
                $moves = ($this->preview)($toPaddockId, $moving, $date, $companyId, $joinOrderId);
            }

            ($this->moveGroup)($moves, $toPaddockId, $companyId, $userId, $source, $bullsGo, $settled !== null ? $settled['plan']->entries() : new ServiceEntryAnswers(), $joinOrderId, $bullIdsGoing, $sameDayTogether);

            if ($settled !== null) {
                $this->review->recordAccepted($settled['plan'], $settled['order_id'], $companyId, $userId);
            }

            return $moves;
        });
    }
}
