<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\ServiceOrders\CloseServiceOrderDTO;
use App\Application\Services\OrderCompletionResolver;
use App\Application\Services\ServiceBullWithdrawal;
use App\Application\Services\PaddockMoveReview;
use App\Application\Services\ServiceEntryAnswers;
use App\Application\Services\ServiceJoining;
use App\Application\UseCases\Paddocks\MoveBatchToPaddockUseCase;
use App\Core\Enums\FemalesAfterService;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * Withdraws the whole torada before the diagnosis.
 *
 * The service ends physically, but the order is not closed: it stays open (BULLS_WITHDRAWN) until
 * its pregnancy diagnosis is complete. Empty verdicts given while the bulls were still in the batch are no longer
 * final and go back to pending.
 *
 * In a juntada its females may still be with the other order's bulls: the user says whether they
 * leave the paddock the same day or stay with those bulls (ServiceJoining::settleEnd).
 */
final class CloseServiceOrderWithBullWithdrawalUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly ServiceBullWithdrawal $bullWithdrawal,
        private readonly OrderCompletionResolver $completionResolver,
        private readonly ServiceJoining $joining,
        private readonly MoveBatchToPaddockUseCase $moveBatch,
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockMoveReview $moveReview
    ) {
    }

    /**
     * @return array{order: ServiceOrderEntity, reopened_female_ids: int[]}
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(CloseServiceOrderDTO $dto): array
    {
        $order = $this->serviceOrderRepository->findById($dto->serviceOrderId, $dto->companyId);
        if ($order === null) {
            throw ServiceOrderDomainException::domainError("La orden de servicio con ID {$dto->serviceOrderId} no existe.");
        }

        if ($order->getStatus() !== ServiceOrderStatus::APPROVED) {
            throw ServiceOrderDomainException::domainError(
                "Solo se puede retirar la torada de una orden en servicio (Estado actual: {$order->getStatus()->value})."
            );
        }

        // An AI order without repaso bulls has nothing to withdraw: its service ends from the menu.
        if ($order->isInsemination() && $order->getActiveMaleCaravanIds() === []) {
            throw ServiceOrderDomainException::domainError(
                "La orden {$order->getCode()} no tiene toros de repaso: el servicio se termina con \"Terminar servicio\" o al cerrar la orden."
            );
        }

        try {
            $completedBy = $this->completionResolver->resolve(
                $dto->companyId,
                $dto->completedByEmployeeId,
                $dto->userId,
                $order->getEmployeeId()
            );
        } catch (DomainException $e) {
            throw ServiceOrderDomainException::domainError($e->getMessage(), 'EMPLOYEE_NOT_FOUND');
        }

        $juntada = $this->joining->endPreview((int) $order->getId(), $dto->companyId);
        $toPaddock = $this->assertFemalesChoice($order, $juntada, $dto);

        return DB::transaction(function () use ($dto, $order, $completedBy, $juntada, $toPaddock): array {
            $bulls = $this->bullWithdrawal->withdraw(
                orderId: (int) $order->getId(),
                companyId: $dto->companyId,
                orderCode: $order->getCode(),
                withdrawalDate: $dto->withdrawalDate,
                bullDestinations: $dto->bullDestinations,
                defaultDestinationBatchId: $dto->defaultDestinationBatchId,
                observations: $dto->observations
            );

            $reopened = $this->serviceOrderRepository->reopenProvisionalEmpties((int) $order->getId());

            // Out of service, its batches move like any batch: where other bulls are, the user says how they stay with them.
            if ($juntada['requires_choice'] && $dto->femalesAfterService === FemalesAfterService::MOVE_OUT) {
                $movingOut = array_map(static fn (array $batch): int => $batch['id'], $juntada['batches']);
                $settled = $this->moveReview->settle($movingOut, $toPaddock['id'], $dto->withdrawalDate, $dto->companyId, false, $dto->placeDecisions);
                if ($settled !== null) {
                    $this->moveReview->carryOut($settled['plan'], $dto->withdrawalDate, $dto->companyId, $dto->userId, PaddockStaySource::MANUAL);
                }
                foreach ($movingOut as $batchId) {
                    ($this->moveBatch)(
                        $batchId,
                        $toPaddock['id'],
                        $dto->withdrawalDate,
                        $dto->companyId,
                        $dto->userId,
                        answers: $settled !== null ? $settled['plan']->entries() : new ServiceEntryAnswers()
                    );
                }
                if ($settled !== null) {
                    $this->moveReview->recordAccepted($settled['plan'], $settled['order_id'], $dto->companyId, $dto->userId);
                }
            }
            $this->joining->settleEnd((int) $order->getId(), $juntada, $dto->withdrawalDate, $dto->femalesAfterService, $toPaddock['name'] ?? null, $dto->companyId, $dto->userId);
            // Females left with this order's bulls by an order that ended before: they part today.
            $this->joining->releaseStranded($dto->withdrawalDate, $dto->companyId, $dto->userId);

            // Reloaded: the withdrawal changed the bulls and the exposures behind the entity.
            $fresh = $this->serviceOrderRepository->findById((int) $order->getId(), $dto->companyId);
            if ($fresh === null) {
                throw ServiceOrderDomainException::domainError('Error al recuperar la orden de servicio.');
            }

            $fresh->withdrawBulls(
                $dto->withdrawalDate,
                $dto->observations !== null && trim($dto->observations) !== '' ? "Retiro: {$dto->observations}" : null
            );
            $fresh->recordCompletedBy($completedBy);

            $saved = $this->serviceOrderRepository->save(
                $fresh,
                $dto->userId,
                "Retiro total de torada ({$bulls} reproductores). La orden sigue abierta hasta completar el diagnóstico de gestación."
            );

            return ['order' => $saved, 'reopened_female_ids' => $reopened];
        });
    }

    /**
     * @param array{paddock: array{id: int, name: ?string}|null, sides: list<array<string, mixed>>, batches: list<array{id: int, name: string}>, requires_choice: bool} $juntada
     * @return array{id: int, name: string}|null the paddock the females go to (MOVE_OUT)
     *
     * @throws ServiceOrderDomainException
     */
    private function assertFemalesChoice(ServiceOrderEntity $order, array $juntada, CloseServiceOrderDTO $dto): ?array
    {
        if (!$juntada['requires_choice']) {
            return null;
        }
        $paddock = $juntada['paddock']['name'] ?? 'el potrero';
        $others = implode(', ', array_column($juntada['sides'], 'code'));

        if ($dto->femalesAfterService === null) {
            throw ServiceOrderDomainException::domainError(
                "{$order->getCode()} comparte {$paddock} con {$others}: decí si sus vacas salen del potrero o se quedan con los toros de {$others}.",
                'FEMALES_IN_JUNTADA'
            );
        }
        if ($dto->femalesAfterService !== FemalesAfterService::MOVE_OUT) {
            return null;
        }
        if ($dto->femalesPaddockId === null || $dto->femalesPaddockId === ($juntada['paddock']['id'] ?? null)) {
            throw ServiceOrderDomainException::domainError("Elegí a qué potrero salen las vacas de {$order->getCode()}.", 'FEMALES_PADDOCK_REQUIRED');
        }
        $target = $this->paddocks->findById($dto->femalesPaddockId, $dto->companyId)
            ?? throw ServiceOrderDomainException::domainError('El potrero elegido no existe.', 'FEMALES_PADDOCK_REQUIRED');

        return ['id' => (int) $target->id, 'name' => (string) $target->name];
    }
}
