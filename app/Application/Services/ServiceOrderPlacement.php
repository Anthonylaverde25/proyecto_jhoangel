<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\UseCases\Paddocks\MoveBatchToPaddockUseCase;
use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Services\BatchWeightService;
use App\Core\ValueObjects\ServicePlaceChoice;
use App\Models\Caravan;

/**
 * Writes where a service order runs (Potreros, Fase 2): the batches it serves from the start (P17)
 * and, for a service with bulls, the place the bulls are (P18). The bulls never change batch: the
 * place is what they share with the females. When the user picked another paddock, the served
 * batches move there on the start day. Must run inside the caller's transaction.
 */
final class ServiceOrderPlacement
{
    public function __construct(
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IPaddockRepository $paddocks,
        private readonly MoveBatchToPaddockUseCase $moveBatch,
        private readonly BatchWeightService $batchWeights,
        private readonly ServiceJoining $joining,
    ) {
    }

    /**
     * Bulls that went out on service: their batch still holds them as head, but no longer measures
     * them (Caravan::resident), so its figures are recomputed as an exit, the same step the curve
     * showed when a bull left the Torada. The company's kilos are kept: the bulls' weight now
     * shows as bulls on service.
     *
     * @param list<int> $bullIds
     */
    public function bullsWentOut(array $bullIds, int $companyId): void
    {
        $batchIds = Caravan::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $bullIds)
            ->whereNotNull('batch_id')
            ->distinct()
            ->pluck('batch_id');
        foreach ($batchIds as $batchId) {
            $this->batchWeights->recalculateBatchWeight((int) $batchId, BatchWeightCause::MOVEMENT_OUT);
        }
    }

    /**
     * The order stopped running with its bulls: each batch they are in counts them again.
     *
     * @param list<int> $bullIds
     */
    public function bullsCameBack(array $bullIds, int $companyId): void
    {
        $batchIds = Caravan::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $bullIds)
            ->whereNotNull('batch_id')
            ->distinct()
            ->pluck('batch_id');
        foreach ($batchIds as $batchId) {
            $this->batchWeights->recalculateBatchWeight((int) $batchId, BatchWeightCause::MOVEMENT_IN);
        }
    }

    /**
     * @param list<int> $servedBatchIds the first one is the batch the order was started from
     * @param list<int> $unplannedBatchIds the ones among them left with the bulls without planning it
     */
    public function place(int $orderId, int $companyId, array $servedBatchIds, string $startDate, bool $withBulls, ServicePlaceChoice $choice, ?int $userId, array $unplannedBatchIds = []): void
    {
        foreach ($servedBatchIds as $batchId) {
            if (($running = $this->places->runningOrderServing($batchId, $companyId)) !== null && $running !== $orderId) {
                throw ServiceOrderDomainException::domainError('Uno de los lotes ya está en otro servicio en curso.', 'BATCH_ALREADY_SERVED');
            }
            $this->places->serveBatch(
                $orderId,
                $companyId,
                $batchId,
                $startDate,
                entryKind: in_array($batchId, $unplannedBatchIds, true) ? ServiceEntryKind::UNPLANNED : ServiceEntryKind::CHOSEN
            );
        }

        $this->places->stampExposedBatches($orderId, $companyId);

        // An AI service has no place of its own: each female is served where she is (P24).
        if (!$withBulls) {
            return;
        }

        $paddockId = $this->resolvePaddock($choice, $servedBatchIds[0], $companyId);
        if ($paddockId !== null) {
            foreach ($servedBatchIds as $batchId) {
                if ($this->paddocks->openStayOf($batchId, $companyId)?->paddockId !== $paddockId) {
                    ($this->moveBatch)($batchId, $paddockId, $startDate, $companyId, $userId, PaddockStaySource::SERVICE_START, followService: false);
                }
            }
        }

        $this->places->openLocation($orderId, $companyId, $paddockId, $startDate, PaddockStaySource::SERVICE_START, $userId);
        // Another order's bulls already there: a juntada, recorded on both orders.
        $this->joining->record($orderId, $paddockId, $startDate, $companyId, $userId);
    }

    private function resolvePaddock(ServicePlaceChoice $choice, int $mainBatchId, int $companyId): ?int
    {
        if ($choice->unregistered) {
            return null;
        }
        if ($choice->paddockId === null) {
            return $this->paddocks->openStayOf($mainBatchId, $companyId)?->paddockId;
        }

        $paddock = $this->paddocks->findById($choice->paddockId, $companyId);
        if ($paddock === null || !$paddock->isActive) {
            throw ServiceOrderDomainException::domainError('El potrero elegido no existe o está archivado.', 'PADDOCK_NOT_FOUND');
        }

        return (int) $paddock->id;
    }
}
