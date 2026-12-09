<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * What an AI client (assistant, MCP) must respect to close a service order by its diagnosis.
 *
 * The closing itself is the screen's: these are only the checks an AI client gets before it, in
 * plain words, so it can ask the user for what is missing instead of failing at the end.
 */
final class AiServiceOrderClosingPolicy
{
    public function __construct(
        private readonly IBatchRepository $batches,
        private readonly IServiceOrderRepository $orders,
    ) {
    }

    /**
     * @return string|null why the order cannot be closed yet, or null when it can
     */
    public function blocker(ServiceOrderEntity $order, int $pendingOnClosingDay): ?string
    {
        $status = $this->statusBlocker($order);
        if ($status !== null) {
            return $status;
        }

        if ($pendingOnClosingDay > 0) {
            return $pendingOnClosingDay === 1
                ? 'Falta el diagnóstico definitivo de 1 vientre.'
                : "Falta el diagnóstico definitivo de {$pendingOnClosingDay} vientres.";
        }

        return null;
    }

    public function statusBlocker(ServiceOrderEntity $order): ?string
    {
        if ($order->getStatus() === ServiceOrderStatus::SUCCESS) {
            return "La orden {$order->getCode()} ya está cerrada.";
        }

        if (!$order->acceptsDiagnosis()) {
            return "La orden {$order->getCode()} no está en servicio ni esperando diagnóstico.";
        }

        return null;
    }

    /** Bulls still in the batch: the closing must say what happens with them. */
    public function needsBullDecision(ServiceOrderEntity $order): bool
    {
        return $order->getStatus() === ServiceOrderStatus::APPROVED && $order->getActiveMaleCaravanIds() !== [];
    }

    /**
     * Animals leave the service batch only to an own, active batch of the company: the same
     * batches the closing screen offers.
     *
     * @throws ServiceOrderDomainException
     */
    public function assertDestination(?int $batchId, ServiceOrderEntity $order, string $who): void
    {
        if ($batchId === null) {
            return;
        }

        $batch = $this->batches->findById($batchId);
        if ($batch === null) {
            throw ServiceOrderDomainException::domainError("El lote de destino de {$who} no existe en la empresa activa.");
        }

        if (in_array($batchId, $this->orders->servedBatchIdsOf((int) $order->getId()), true)) {
            throw ServiceOrderDomainException::domainError("El lote de destino de {$who} no puede ser un lote del servicio.");
        }

        if (!$batch->isActive() || $batch->isSystem() || $batch->isExternal()) {
            throw ServiceOrderDomainException::domainError(
                "El lote '{$batch->getName()}' no puede recibir {$who}: tiene que ser un lote propio y activo."
            );
        }
    }
}
