<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockMovePreview;

/**
 * What bringing batches that are in no paddock into one will do: all of them on the same date. A
 * batch that is already in a paddock is moved or rotated instead, so its exit is seen.
 */
final class PreviewBringBatchesToPaddockUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockMovePlanner $planner,
    ) {
    }

    /**
     * @param list<int> $batchIds
     * @return list<PaddockMovePreview>
     */
    public function __invoke(int $toPaddockId, array $batchIds, string $date, int $companyId, ?int $joinOrderId = null): array
    {
        $chosen = array_values(array_unique($batchIds));
        if ($chosen === []) {
            throw PaddockException::on('batch_ids', 'Marcá al menos un lote para traer.');
        }

        foreach ($chosen as $batchId) {
            $stay = $this->paddocks->openStayOf($batchId, $companyId);
            if ($stay !== null) {
                $name = $this->paddocks->findBatch($batchId, $companyId)?->name ?? 'Un lote marcado';
                throw PaddockException::on('batch_ids', "{$name} ya está en un potrero: usá «Mover».");
            }
        }

        return array_map(
            fn (int $batchId): PaddockMovePreview => $this->planner->plan($batchId, $toPaddockId, $date, $companyId, $chosen, $joinOrderId),
            $chosen,
        );
    }
}
