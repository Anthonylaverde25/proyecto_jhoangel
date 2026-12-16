<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\HeiferDestination;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderInseminationRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\BatchWeightService;
use Illuminate\Support\Facades\DB;

/**
 * "Anular orden": a service order that already started was loaded by mistake, so it is undone as
 * if it never happened. Its bulls get back the trip they had (the movements it wrote are erased),
 * its days stop holding bulls and females, and the order stays in the history as cancelled with
 * its reason.
 *
 * What the order produced in the field is never erased: with a tacto loaded, an insemination
 * still standing, a continuation order or a bull that died in the service it is refused. A bull
 * that moved again afterwards is refused too: his later trip would start from a batch he never
 * left. Who may do it is the route's business (breeding.services.void).
 */
final class VoidServiceOrderUseCase
{
    /** Started orders. A planned or draft one is cancelled from its row. */
    private const VOIDABLE = [
        ServiceOrderStatus::APPROVED,
        ServiceOrderStatus::BULLS_WITHDRAWN,
        ServiceOrderStatus::SERVICE_ENDED,
    ];

    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderInseminationRepository $inseminations,
        private readonly BatchWeightService $batchWeightService,
        private readonly \App\Application\Services\ServiceOrderPlacement $placement,
        private readonly IServiceOrderPlaceRepository $places
    ) {
    }

    /**
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $orderId, int $companyId, int $userId, string $reason): ServiceOrderEntity
    {
        $order = $this->orders->findById($orderId, $companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');
        $this->assertVoidable($order);

        $reason = trim($reason);
        if ($reason === '') {
            throw ServiceOrderDomainException::domainError('Indicá el motivo de la anulación.');
        }

        $diagnosed = $this->orders->countFemalesWithVerdict($orderId, $companyId);
        if ($diagnosed > 0) {
            throw ServiceOrderDomainException::domainError(
                "La orden {$order->getCode()} tiene el tacto cargado en {$diagnosed} vientre(s): una orden con diagnósticos no se anula."
            );
        }

        $live = $order->isInsemination() ? $this->inseminations->liveCountByOrder($orderId) : 0;
        if ($live > 0) {
            throw ServiceOrderDomainException::domainError(
                "La orden tiene {$live} inseminación(es) vigente(s): anulalas antes de anular la orden."
            );
        }

        $children = $this->orders->findChildOrderCodes($orderId, $companyId);
        if ($children !== []) {
            throw ServiceOrderDomainException::domainError(
                'La orden continúa en ' . implode(', ', $children) . ': anulá esa orden primero.'
            );
        }

        $stays = $this->orders->findBullStaysToVoid($orderId, $companyId);
        foreach ($stays as $stay) {
            if ($stay['died']) {
                throw ServiceOrderDomainException::domainError(
                    "El toro {$stay['identification']} murió durante esta orden: su baja no se deshace anulando la orden."
                );
            }
            if ($stay['later_movement_day'] !== null) {
                throw ServiceOrderDomainException::domainError(
                    "El toro {$stay['identification']} se movió el " . date('d/m/Y', (int) strtotime($stay['later_movement_day']))
                    . ' después de esta orden: corregí ese movimiento antes de anularla.'
                );
            }
        }

        DB::transaction(function () use ($order, $orderId, $companyId, $userId, $reason, $stays): void {
            $touchedBatchIds = $this->orders->undoBullStays($stays, $companyId);

            $this->orders->markVoided($orderId, $companyId, $userId, $reason, [
                'voided' => true,
                'bulls' => array_map(fn (array $stay) => [
                    'caravan_id' => $stay['caravan_id'],
                    'identification' => $stay['identification'],
                    'erased_movements' => count($stay['movement_ids']),
                ], $stays),
            ]);

            // What the user said of the heifers is about them, not about the order: it stays.
            if (in_array(HeiferDestination::REPLACEMENT, $this->places->heiferDestinationsOf($orderId, $companyId), true)) {
                $this->orders->addHistoryNote($orderId, $companyId, $userId, 'Las vaquillonas que pasaron a Reposición con esta orden siguen en Reposición.');
            }

            // The bulls never left their batch: it counts them again; a registered order's undone
            // movements touched other batches too.
            $bulls = $order->getMaleCaravanIds();
            $this->placement->bullsCameBack($bulls, $companyId);
            foreach ($touchedBatchIds as $batchId) {
                $this->batchWeightService->recalculateBatchWeight($batchId, BatchWeightCause::MOVEMENT_IN);
            }
        });

        return $this->orders->findById($orderId, $companyId)
            ?? throw ServiceOrderDomainException::domainError('Error al recuperar la orden anulada.');
    }

    /**
     * @throws ServiceOrderDomainException
     */
    private function assertVoidable(ServiceOrderEntity $order): void
    {
        $status = $order->getStatus();
        if (in_array($status, self::VOIDABLE, true)) {
            return;
        }

        throw ServiceOrderDomainException::domainError(match ($status) {
            ServiceOrderStatus::PLANNED, ServiceOrderStatus::DRAFT => 'La orden no empezó: se cancela desde su fila ("Cancelar orden").',
            ServiceOrderStatus::SUCCESS => "La orden {$order->getCode()} ya se cerró con su diagnóstico: no se puede anular.",
            default => "La orden {$order->getCode()} ya está anulada.",
        });
    }
}
