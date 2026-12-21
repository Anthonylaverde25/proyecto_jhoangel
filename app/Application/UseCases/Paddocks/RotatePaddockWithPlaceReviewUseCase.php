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
 * A rotation with the answers of its place review: the same steps as MoveBatchWithPlaceReviewUseCase,
 * for every batch that rotates together.
 */
final class RotatePaddockWithPlaceReviewUseCase
{
    public function __construct(
        private readonly PaddockMoveReview $review,
        private readonly PreviewPaddockRotationUseCase $preview,
        private readonly RotatePaddockUseCase $rotate,
    ) {
    }

    /**
     * @param list<int>|null $batchIds
     * @param list<PlaceDecision> $decisions
     * @return list<PaddockMovePreview>
     */
    public function __invoke(
        int $fromPaddockId,
        int $toPaddockId,
        ?array $batchIds,
        string $date,
        int $companyId,
        ?int $userId,
        PaddockStaySource $source,
        ?bool $bullsGo,
        array $decisions,
        ?int $joinOrderId = null,
        ?array $bullIdsGoing = null,
        ?bool $sameDayTogether = null,
    ): array {
        return DB::transaction(function () use ($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId, $userId, $source, $bullsGo, $decisions, $joinOrderId, $bullIdsGoing, $sameDayTogether) {
            $moving = array_map(
                static fn (PaddockMovePreview $move): int => $move->batch->id,
                ($this->preview)($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId)
            );
            $settled = $this->review->settle($moving, $toPaddockId, $date, $companyId, $bullsGo, $decisions, $joinOrderId);
            if ($settled !== null) {
                $this->review->carryOut($settled['plan'], $date, $companyId, $userId, $source);
            }

            $moves = ($this->rotate)($fromPaddockId, $toPaddockId, $moving, $date, $companyId, $userId, $source, $bullsGo, $settled !== null ? $settled['plan']->entries() : new ServiceEntryAnswers(), $joinOrderId, $bullIdsGoing, $sameDayTogether);

            if ($settled !== null) {
                $this->review->recordAccepted($settled['plan'], $settled['order_id'], $companyId, $userId);
            }

            return $moves;
        });
    }
}
