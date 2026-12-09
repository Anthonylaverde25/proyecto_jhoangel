<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Services\PaddockMovePolicy;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockMovePreview;

/**
 * Reads what a move needs and asks the policy what it will do. Shared by the preview, the move and
 * the rotation, so the screen, the AI and the write see the same result.
 */
final class PaddockMovePlanner
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockMovePolicy $policy,
    ) {
    }

    /** @param list<int> $alsoArriving batches that enter the same paddock in the same operation (a rotation) */
    public function plan(int $batchId, ?int $paddockId, string $date, int $companyId, array $alsoArriving = []): PaddockMovePreview
    {
        $batch = $this->paddocks->findBatch($batchId, $companyId)
            ?? throw PaddockException::on('batch_id', 'El lote no existe.');

        $target = null;
        $occupants = [];
        if ($paddockId !== null) {
            $target = $this->paddocks->findById($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            $occupants = array_values(array_filter(
                $this->paddocks->batchesIn($paddockId, $companyId),
                fn (PaddockBatch $b) => $b->id !== $batchId,
            ));
            foreach ($alsoArriving as $otherId) {
                if ($otherId !== $batchId && ($other = $this->paddocks->findBatch($otherId, $companyId)) !== null) {
                    $occupants[] = $other;
                }
            }
        }

        return $this->policy->preview(
            $batch,
            $this->paddocks->openStayOf($batchId, $companyId),
            $this->paddocks->lastStayOf($batchId, $companyId),
            $target,
            $occupants,
            $date,
            now()->toDateString(),
        );
    }
}
