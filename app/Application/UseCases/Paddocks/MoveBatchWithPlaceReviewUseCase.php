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
 * A move with the answers of its place review (screen and AI): checked before anything moves, then
 * the unfit females are set aside and the other batches moved out, the batch moves, and what was
 * left with the bulls on purpose is noted on the order. All in one transaction.
 */
final class MoveBatchWithPlaceReviewUseCase
{
    public function __construct(
        private readonly PaddockMoveReview $review,
        private readonly MoveBatchToPaddockUseCase $move,
    ) {
    }

    /** @param list<PlaceDecision> $decisions */
    public function __invoke(
        int $batchId,
        ?int $paddockId,
        string $date,
        int $companyId,
        ?int $userId,
        PaddockStaySource $source,
        ?bool $bullsGo,
        array $decisions,
        ?int $joinOrderId = null,
        ?array $bullIdsGoing = null,
        ?bool $sameDayTogether = null,
    ): PaddockMovePreview {
        return DB::transaction(function () use ($batchId, $paddockId, $date, $companyId, $userId, $source, $bullsGo, $decisions, $joinOrderId, $bullIdsGoing, $sameDayTogether) {
            $settled = $this->review->settle([$batchId], $paddockId, $date, $companyId, $bullsGo, $decisions, $joinOrderId);
            if ($settled !== null) {
                $this->review->carryOut($settled['plan'], $date, $companyId, $userId, $source);
            }

            $move = ($this->move)($batchId, $paddockId, $date, $companyId, $userId, $source, $bullsGo, true, $settled !== null ? $settled['plan']->entries() : new ServiceEntryAnswers(), $joinOrderId, $bullIdsGoing, $sameDayTogether);

            if ($settled !== null) {
                $this->review->recordAccepted($settled['plan'], $settled['order_id'], $companyId, $userId);
            }

            return $move;
        });
    }
}
