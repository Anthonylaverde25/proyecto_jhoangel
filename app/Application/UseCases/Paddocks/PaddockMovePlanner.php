<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Entities\ServiceOrderBatchEntity;
use App\Core\ValueObjects\PaddockMoveService;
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
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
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

        $preview = $this->policy->preview(
            $batch,
            $this->paddocks->openStayOf($batchId, $companyId),
            $this->paddocks->lastStayOf($batchId, $companyId),
            $target,
            $occupants,
            $date,
            now()->toDateString(),
        );

        return $preview->withService($this->serviceOf($batchId, array_merge([$batchId], $alsoArriving), $companyId));
    }

    /**
     * The order serving the batch, if any, and whether its bulls go by default: the same rule the
     * write applies when nobody answers (every served batch moves).
     *
     * @param list<int> $moving every batch moving in this operation
     */
    private function serviceOf(int $batchId, array $moving, int $companyId): ?PaddockMoveService
    {
        $orderId = $this->places->runningOrderServing($batchId, $companyId);
        $order = $orderId !== null ? $this->orders->findById($orderId, $companyId) : null;
        if ($order === null) {
            return null;
        }

        $served = $this->places->runningBatchesOf($orderId, $companyId);
        $staying = array_filter($served, static fn (ServiceOrderBatchEntity $b) => !in_array($b->batchId, $moving, true));

        return new PaddockMoveService(
            $orderId,
            $order->getCode(),
            array_map(static fn (ServiceOrderBatchEntity $b) => ['id' => $b->batchId, 'name' => $b->batchName], $served),
            $staying === [],
        );
    }
}
