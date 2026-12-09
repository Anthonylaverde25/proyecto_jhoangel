<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Enums\PaddockStaySource;
use App\Core\ValueObjects\PaddockMovePreview;
use Illuminate\Support\Facades\DB;

/**
 * Rotates a paddock (P21): the chosen batches move together, with the same date, in one transaction.
 * In Fase 2 the service order in the paddock moves with them.
 */
final class RotatePaddockUseCase
{
    public function __construct(
        private readonly PreviewPaddockRotationUseCase $preview,
        private readonly MoveBatchToPaddockUseCase $move,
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
    ): array {
        return DB::transaction(function () use ($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId, $userId, $source) {
            $moves = ($this->preview)($fromPaddockId, $toPaddockId, $batchIds, $date, $companyId);
            foreach ($moves as $move) {
                $this->move->apply($move, $companyId, $userId, $source);
            }

            return $moves;
        });
    }
}
