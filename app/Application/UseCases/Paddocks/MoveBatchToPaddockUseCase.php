<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\ServiceOrderPaddockFollower;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockMovePreview;
use Illuminate\Support\Facades\DB;

/**
 * The only way a batch changes paddock: closes its open stay on the date and opens the new one on
 * the same date, in one transaction. A null paddock takes the batch out of every paddock (it is
 * then its own space again). A service order serving the batch follows it (P22) unless the bulls
 * are said to stay.
 */
final class MoveBatchToPaddockUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockMovePlanner $planner,
        private readonly ServiceOrderPaddockFollower $follower,
    ) {
    }

    /** @param list<int> $reviewedBatchIds batches answered in the move's place review (PaddockMoveReview) */
    public function __invoke(
        int $batchId,
        ?int $paddockId,
        string $date,
        int $companyId,
        ?int $userId,
        PaddockStaySource $source = PaddockStaySource::MANUAL,
        ?bool $bullsGo = null,
        bool $followService = true,
        array $reviewedBatchIds = [],
    ): PaddockMovePreview {
        return DB::transaction(function () use ($batchId, $paddockId, $date, $companyId, $userId, $source, $bullsGo, $followService, $reviewedBatchIds) {
            $move = $this->planner->plan($batchId, $paddockId, $date, $companyId);
            $this->apply($move, $companyId, $userId, $source);
            if ($followService) {
                $this->follower->afterMove([$batchId], $paddockId, $move->date, $companyId, $userId, $source, $bullsGo, $reviewedBatchIds);
            }

            return $move;
        });
    }

    /** Writes a planned move. Callers own the transaction. */
    public function apply(PaddockMovePreview $move, int $companyId, ?int $userId, PaddockStaySource $source): void
    {
        if ($move->from !== null) {
            $exit = $move->to !== null ? PaddockStayExitSource::MOVED : PaddockStayExitSource::MANUAL;
            $this->paddocks->closeStay($move->from->id, $companyId, $move->date, $exit);
        }
        if ($move->to !== null) {
            $this->paddocks->openStay($companyId, $move->batch->id, (int) $move->to->id, $move->date, $source, $userId);
        }
    }
}
