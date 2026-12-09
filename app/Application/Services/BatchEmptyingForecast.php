<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockMovementForecast;

/**
 * Before a sale, a death or a transfer is confirmed: which batch is left empty and which paddock it
 * leaves, and which destination batch is in no paddock. Informative: nothing here stops the move.
 */
final class BatchEmptyingForecast
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    /**
     * @param list<int> $caravanIds the animals that leave their batch
     * @param list<int> $destinationBatchIds the batches that receive them
     */
    public function __invoke(array $caravanIds, array $destinationBatchIds, int $companyId): PaddockMovementForecast
    {
        $destinations = array_values(array_unique(array_map('intval', $destinationBatchIds)));

        $notices = [];
        foreach ($this->paddocks->sourceBatchesOf(array_values(array_unique(array_map('intval', $caravanIds))), $companyId) as $source) {
            if ($source['leaving'] < $source['total'] || in_array($source['batch_id'], $destinations, true)) {
                continue;
            }
            $stay = $this->paddocks->openStayOf($source['batch_id'], $companyId);
            if ($stay === null) {
                continue;
            }
            $batch = $stay->batchName ?? $this->paddocks->findBatch($source['batch_id'], $companyId)?->name ?? 'El lote';
            $paddock = $stay->paddockName ?? 'su potrero';
            $notices[] = [
                'batch_id' => $source['batch_id'],
                'batch_name' => $batch,
                'paddock_id' => $stay->paddockId,
                'paddock_name' => $paddock,
                'message' => "{$batch} queda vacío y deja {$paddock}.",
            ];
        }

        $prompts = [];
        foreach ($destinations as $batchId) {
            $batch = $this->paddocks->findBatch($batchId, $companyId);
            if ($batch === null || !$batch->canOccupyAPaddock() || $this->paddocks->openStayOf($batchId, $companyId) !== null) {
                continue;
            }
            $last = $this->paddocks->lastStayOf($batchId, $companyId);
            $prompts[] = [
                'batch_id' => $batchId,
                'batch_name' => $batch->name,
                'last_paddock' => $last === null ? null : ['id' => $last->paddockId, 'name' => (string) $last->paddockName],
            ];
        }

        return new PaddockMovementForecast($notices, $prompts);
    }
}
