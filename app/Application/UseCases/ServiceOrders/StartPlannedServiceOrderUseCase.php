<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\ServiceOrders\StartBatchServiceOrderDTO;
use App\Application\Services\PendingTactoFemales;
use App\Application\Services\PostpartumRestReview;
use App\Application\UseCases\Batches\StartBatchServiceOrderUseCase;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\ServicePlaceChoice;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\Interfaces\IServicePlaceReader;

/**
 * "Iniciar" a planned order, on the day it really starts. Every rule of a new service applies again:
 * since it was planned, a cow may have been sold or a bull fallen ill.
 */
final class StartPlannedServiceOrderUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly ICaravanRepository $caravans,
        private readonly StartBatchServiceOrderUseCase $startService,
        private readonly PendingTactoFemales $pendingTacto,
        private readonly PostpartumRestReview $postpartumRest,
        private readonly IServicePlaceReader $placeReader
    ) {
    }

    /**
     * @param ServicePlaceChoice|null $place where the bulls go out; null = the planned paddock, or
     *                                       where the batch is when the plan named none (P8)
     * @param list<int>|null $maleIds the bulls on the day, when the user changed the planned ones
     * @param list<PlaceDecision> $placeDecisions the answer to each group of the place review (P12)
     * @return array{order: ServiceOrderEntity, warnings: list<string>}
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $orderId, int $companyId, int $userId, string $startDate, ?ServicePlaceChoice $place = null, ?array $maleIds = null, array $placeDecisions = []): array
    {
        $order = $this->orders->findById($orderId, $companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');
        if ($order->getStatus() !== ServiceOrderStatus::PLANNED) {
            throw ServiceOrderDomainException::domainError("La orden {$order->getCode()} no está planificada.");
        }

        $day = substr($startDate, 0, 10);
        if ($day > now()->toDateString()) {
            throw ServiceOrderDomainException::domainError('La fecha real de inicio no puede ser futura.');
        }

        $individually = $order->isControlledService() || $order->getServiceMethod()->picksFemalesIndividually();
        $picked = $individually ? $this->stillServiceable($order) : null;
        $dropped = $individually ? count($order->getFemaleCaravanIds()) - count($picked) : 0;

        $planned = $this->orders->servedBatchIdsOf($orderId);
        $started = ($this->startService)(new StartBatchServiceOrderDTO(
            batchId: $planned[0] ?? throw ServiceOrderDomainException::domainError('La orden planificada no tiene lote.'),
            otherServedBatchIds: array_slice($planned, 1),
            companyId: $companyId,
            userId: $userId,
            maleCaravanIds: $order->getServiceMethod()->needsBulls() ? ($maleIds ?? $order->getMaleCaravanIds()) : [],
            selectedFemaleCaravanIds: $picked,
            plannedStartDate: $day,
            plannedEndDate: $order->getPlannedEndDate(),
            serviceType: $order->getServiceType(),
            isControlledService: $order->isControlledService(),
            observations: $order->getObservations(),
            serviceMethod: $order->getServiceMethod(),
            plannedSemen: $this->plannedSemen($order, $picked ?? []),
            plannedOrderId: $orderId,
            // Whoever planned it saw the postpartum rest and confirmed it then.
            acceptNotRested: true,
            employeeId: $order->getEmployeeId(),
            place: $place ?? (($plannedPaddock = $this->placeReader->plannedPaddockOf($orderId, $companyId)) !== null
                ? ServicePlaceChoice::paddock($plannedPaddock)
                : ServicePlaceChoice::whereTheBatchIs()),
            placeDecisions: $placeDecisions
        ));

        $warnings = $dropped > 0 ? ["{$dropped} vientre(s) planificado(s) ya no están disponibles o tienen el tacto pendiente en otra orden, y quedaron afuera."] : [];
        $pending = $this->pendingTacto->of($started->getFemaleCaravanIds(), $companyId, $started->getId());
        if ($pending !== []) {
            $warnings[] = "También esperan el tacto en otra orden: {$this->pendingTacto->describe($pending)}. Con un solo tacto alcanza: al cerrar te preguntamos cuándo se preñaron.";
        }
        $rest = $this->postpartumRest->warning(
            $this->postpartumRest->review($started->getFemaleCaravanIds(), $order->getServiceMethod(), $day, $order->getPlannedEndDate()),
            $order->getServedBatchesLabel() ?? $order->getCode()
        );
        if ($rest !== null) {
            $warnings[] = $rest;
        }

        return ['order' => $started, 'warnings' => $warnings];
    }

    /**
     * The females picked when planning that can still be served.
     *
     * @return int[]
     */
    private function stillServiceable(ServiceOrderEntity $order): array
    {
        $serviceable = [];
        foreach ($this->orders->servedBatchIdsOf((int) $order->getId()) as $batchId) {
            array_push($serviceable, ...$this->caravans->findServiceableFemaleIdsInBatch($batchId, true));
        }
        $picked = array_values(array_diff(
            array_intersect($order->getFemaleCaravanIds(), $serviceable),
            array_keys($this->pendingTacto->of($order->getFemaleCaravanIds(), $order->getCompanyId()))
        ));
        if ($picked === []) {
            throw ServiceOrderDomainException::domainError("Ninguno de los vientres planificados en {$order->getCode()} sigue disponible en el lote.");
        }

        return $picked;
    }

    /**
     * @param int[] $femaleIds
     * @return array<int, int>
     */
    private function plannedSemen(ServiceOrderEntity $order, array $femaleIds): array
    {
        $planned = [];
        foreach ($order->getFemaleExposures() as $female) {
            $itemId = $female['planned_semen_item_id'] ?? null;
            if ($itemId !== null && in_array((int) $female['female_caravan_id'], $femaleIds, true)) {
                $planned[(int) $female['female_caravan_id']] = (int) $itemId;
            }
        }

        return $planned;
    }
}
