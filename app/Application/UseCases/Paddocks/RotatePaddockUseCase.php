<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\ServiceEntryAnswers;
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
        private readonly MoveBatchGroupToPaddock $moveGroup,
    ) {
    }

    /**
     * @param list<int>|null $batchIds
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
        ServiceEntryAnswers $answers = new ServiceEntryAnswers(),
        ?int $joinOrderId = null,
        ?array $bullIdsGoing = null,
        ?bool $sameDayTogether = null,
    ): array {
        return DB::transaction(function () use ($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId, $userId, $source, $bullsGo, $answers, $joinOrderId, $bullIdsGoing, $sameDayTogether) {
            $moves = ($this->preview)($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId, $joinOrderId);
            ($this->moveGroup)($moves, $toPaddockId, $companyId, $userId, $source, $bullsGo, $answers, $joinOrderId, $bullIdsGoing, $sameDayTogether);

            return $moves;
        });
    }
}
