<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Application\Services\CaravanBatchMover;
use App\Core\Entities\ExitOrderEntity;
use App\Core\Enums\SaleVoidMovement;
use App\Core\Exceptions\ExitOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IExitOrderRepository;
use App\Core\Interfaces\IExitSaleReversalRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * «Anular venta»: a sale from which animals already left is voided and every animal goes back
 * as if it had never left. Each one returns to the batch it left, on the day it left, with a
 * SALE_VOID movement that cancels the sale in the batch curves; the batch goes back to the
 * paddock the sale emptied; females go back to their service and pregnancy; calves go back to
 * their mother's foot; the weighings of the load are removed. The order stays, cancelled with
 * its reason and its lines as VOIDED. A DTE already loaded stays in force at SENASA: the person
 * acknowledges it, and it never blocks.
 */
final class VoidExitSaleUseCase
{
    public function __construct(
        private readonly ExitOrderOfCompany $orderOfCompany,
        private readonly ExitSaleVoidPlanner $planner,
        private readonly IExitOrderRepository $orders,
        private readonly IExitSaleReversalRepository $reversal,
        private readonly IBatchRepository $batches,
        private readonly IPaddockRepository $paddocks,
        private readonly CaravanBatchMover $mover,
        private readonly IServiceOrderRepository $serviceOrders,
    ) {
    }

    /**
     * @throws ExitOrderDomainException not a sale that can be voided, no reason, an animal that
     *         cannot go back, or a DTE not acknowledged
     */
    public function __invoke(int $orderId, string $reason, bool $dteAcknowledged, int $companyId, ?int $userId): ExitOrderEntity
    {
        return DB::transaction(function () use ($orderId, $reason, $dteAcknowledged, $companyId, $userId): ExitOrderEntity {
            $order = ($this->orderOfCompany)($orderId, $companyId);
            if (!$order->canVoidSale()) {
                throw ExitOrderDomainException::invalidTransition($order->getStatus()->label(), 'anular como venta');
            }
            if (trim($reason) === '') {
                throw ExitOrderDomainException::reasonRequired();
            }

            $plan = $this->planner->plan($order);
            if ($plan->isBlocked()) {
                throw ExitOrderDomainException::many($plan->blockers);
            }
            if ($plan->dteNumbers !== [] && !$dteAcknowledged) {
                throw ExitOrderDomainException::on('dte_acknowledged', 'El DTE ' . implode(', ', $plan->dteNumbers) . ' sigue vigente en SENASA: confirmá que lo vas a anular allá.');
            }

            $order->voidSale($reason);

            foreach ($plan->weighings as $weighing) {
                $this->reversal->removeWeighing($weighing['weight_id'], $weighing['caravan_id']);
            }
            foreach ($plan->pregnancies as $gestationId) {
                $this->reversal->reopenPregnancy($gestationId);
            }
            $this->reversal->restoreNursing($plan->nursing);
            foreach ($plan->exposures as $exposure) {
                $this->reversal->restoreExposure($exposure['id'], $exposure['until'], $exposure['reason']);
            }
            $this->reversal->clearExitWeight($plan->caravanIds);
            foreach ($plan->bulls as $bull) {
                $this->reversal->restoreBull($bull['row_id'], $bull['active']);
            }
            foreach ($plan->servedBatches as $rowId) {
                $this->reversal->reopenServedBatch($rowId);
            }
            foreach ($plan->serviceNotes as $note) {
                $this->serviceOrders->addHistoryNote($note['order_id'], $companyId, $userId, $note['note']);
            }

            $observation = "Anulación de la venta {$order->getCode()}: {$reason}";
            foreach ($plan->returns as $return) {
                $batch = $return['batch'];
                if (!$batch->isActive()) {
                    $batch->activate();
                    $batch = $this->batches->save($batch);
                }
                $this->mover->move($return['caravans'], $batch, new \DateTime($return['date']), SaleVoidMovement::TYPE, $observation, $userId);
            }

            foreach ($plan->staysToReopen as $stayId) {
                $this->paddocks->reopenStay($stayId, $companyId);
            }

            return $this->orders->save($order, $userId, $reason, [
                'action' => 'void_sale',
                'voided' => count($plan->caravanIds),
                'dte_numbers' => $plan->dteNumbers,
            ]);
        });
    }
}
