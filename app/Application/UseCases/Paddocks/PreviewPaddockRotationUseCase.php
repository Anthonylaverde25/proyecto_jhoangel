<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockMovePreview;

/**
 * What rotating a paddock will do (P21): the chosen batches of a paddock go to another one on the
 * same date. Without a choice, every batch in it goes.
 */
final class PreviewPaddockRotationUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockMovePlanner $planner,
    ) {
    }

    /**
     * @param list<int>|null $batchIds
     * @return list<PaddockMovePreview>
     */
    public function __invoke(int $fromPaddockId, int $toPaddockId, ?array $batchIds, string $date, int $companyId, ?int $joinOrderId = null): array
    {
        $from = $this->paddocks->findById($fromPaddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
        if ($fromPaddockId === $toPaddockId) {
            throw PaddockException::on('to_paddock_id', 'Elegí un potrero distinto de ' . $from->name . '.');
        }

        $inside = array_map(fn (PaddockBatch $b) => $b->id, $this->paddocks->batchesIn($fromPaddockId, $companyId));
        if ($inside === []) {
            throw PaddockException::on('batch_ids', "{$from->name} no tiene lotes.");
        }

        $chosen = $batchIds === null ? $inside : array_values(array_unique(array_map('intval', $batchIds)));
        if ($chosen === []) {
            throw PaddockException::on('batch_ids', 'Marcá al menos un lote para rotar.');
        }
        $outside = array_diff($chosen, $inside);
        if ($outside !== []) {
            throw PaddockException::on('batch_ids', "Hay lotes marcados que no están en {$from->name}.");
        }

        return array_map(
            fn (int $batchId) => $this->planner->plan($batchId, $toPaddockId, $date, $companyId, $chosen, $joinOrderId),
            $chosen,
        );
    }
}
