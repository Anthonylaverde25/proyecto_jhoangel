<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\BullReplacementReason;
use App\Core\Enums\ServiceOrderMaleStatus;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanMovement;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderMale;

/**
 * Taking an active bull out of a running service order, shared by the replacement (another
 * bull comes in) and the plain retirement (no spare bull, e.g. a venereal positive).
 */
final class ServiceBullRetirement
{
    public function __construct(private readonly IServiceOrderRepository $orders)
    {
    }

    /**
     * @return array{0: ServiceOrder, 1: Caravan, 2: ServiceOrderMale}
     *
     * @throws ServiceOrderDomainException
     */
    public function loadActiveBull(int $serviceOrderId, int $bullId, int $companyId): array
    {
        $serviceOrder = ServiceOrder::withoutGlobalScopes()
            ->where('id', $serviceOrderId)
            ->where('company_id', $companyId)
            ->first();

        if ($serviceOrder === null) {
            throw ServiceOrderDomainException::domainError("La orden de servicio con ID {$serviceOrderId} no existe.");
        }

        if ($serviceOrder->status !== ServiceOrderStatus::APPROVED->value) {
            throw ServiceOrderDomainException::domainError(
                "Solo se pueden retirar o sustituir reproductores en órdenes de servicio aprobadas o en curso (Estado actual: {$serviceOrder->status})."
            );
        }

        $bull = Caravan::withoutGlobalScopes()
            ->where('id', $bullId)
            ->where('company_id', $companyId)
            ->first();

        if ($bull === null) {
            throw ServiceOrderDomainException::domainError("El reproductor saliente con ID {$bullId} no fue encontrado.");
        }

        $serviceMale = ServiceOrderMale::withoutGlobalScopes()
            ->where('service_order_id', $serviceOrder->id)
            ->where('male_caravan_id', $bullId)
            ->first();

        if ($serviceMale === null) {
            throw ServiceOrderDomainException::domainError(
                "El reproductor #{$bull->identification} no está asignado a la orden de servicio {$serviceOrder->code}."
            );
        }

        if ($serviceMale->status !== ServiceOrderMaleStatus::ACTIVE->value) {
            throw ServiceOrderDomainException::domainError(
                "El reproductor #{$bull->identification} ya no se encuentra activo en esta orden de servicio (Estado: {$serviceMale->status})."
            );
        }

        return [$serviceOrder, $bull, $serviceMale];
    }

    /**
     * When a bull's stay in the order closes: not before he joined it, not in the future, and not
     * before the last recorded movement of the bulls that move that day (the outgoing one and, on a
     * replacement, the incoming one). The stays decide which bulls can be the sire of each calf,
     * and a back-dated movement must not land before one already recorded.
     *
     * @throws ServiceOrderDomainException
     */
    public function assertStayClosesOn(
        string $date,
        ServiceOrderMale $serviceMale,
        Caravan $outgoingBull,
        ?Caravan $incomingBull = null
    ): void {
        $day = substr($date, 0, 10);
        $label = fn (string $isoDay): string => date('d/m/Y', (int) strtotime($isoDay));

        if ($day > now()->toDateString()) {
            throw ServiceOrderDomainException::domainError(
                "La fecha {$label($day)} es futura: el toro sale del servicio el día en que efectivamente se lo retira."
            );
        }

        $joinedAt = $serviceMale->joined_at !== null ? substr((string) $serviceMale->joined_at, 0, 10) : null;
        if ($joinedAt !== null && $day < $joinedAt) {
            throw ServiceOrderDomainException::domainError(
                "La fecha {$label($day)} es anterior a la entrada de #{$outgoingBull->identification} al servicio ({$label($joinedAt)})."
            );
        }

        foreach (array_filter([$outgoingBull, $incomingBull]) as $bull) {
            $lastMovedOn = CaravanMovement::withoutGlobalScopes()
                ->where('caravan_id', $bull->id)
                ->max('movement_date');

            if ($lastMovedOn !== null && $day < substr((string) $lastMovedOn, 0, 10)) {
                throw ServiceOrderDomainException::domainError(
                    "La fecha {$label($day)} es anterior al último movimiento de #{$bull->identification} "
                    . "({$label(substr((string) $lastMovedOn, 0, 10))}): elegí una fecha posterior."
                );
            }
        }
    }

    /**
     * Where the bull goes: the requested batch, or back to the batch he came from (nowhere
     * when he died). With neither, the user has to say it: a bull never stays with the
     * females once he is out of the service.
     *
     * @throws ServiceOrderDomainException
     */
    public function resolveDestination(
        ServiceOrder $serviceOrder,
        Caravan $bull,
        BullReplacementReason $reason,
        ?int $destinationBatchId,
        int $companyId
    ): ?int {
        if ($reason === BullReplacementReason::DEATH) {
            return null;
        }

        if ($destinationBatchId === null) {
            $destinationBatchId = $this->orders->findBullOrigins((int) $serviceOrder->batch_id, [(int) $bull->id], $companyId)[(int) $bull->id]['batch_id'] ?? null;
        }

        if ($destinationBatchId === null) {
            throw ServiceOrderDomainException::domainError(
                "No se sabe de qué lote vino el toro #{$bull->identification}: indicá a qué lote va."
            );
        }

        $exists = Batch::withoutGlobalScopes()
            ->where('id', $destinationBatchId)
            ->where('company_id', $companyId)
            ->exists();
        if (!$exists) {
            throw ServiceOrderDomainException::domainError("El lote de destino con ID {$destinationBatchId} no existe en esta empresa.");
        }

        return $destinationBatchId;
    }

    /**
     * Close the bull's stay in the order and move him out of the serviced batch.
     */
    public function retire(
        ServiceOrder $serviceOrder,
        Caravan $bull,
        ServiceOrderMale $serviceMale,
        BullReplacementReason $reason,
        string $date,
        ?int $destinationBatchId,
        ?string $notes,
        int $companyId
    ): void {
        $serviceMale->update([
            'status'                    => ServiceOrderMaleStatus::forRetirement($reason)->value,
            'retired_at'                => $date,
            'exit_reason'               => $reason->value,
            'exit_notes'                => $notes,
            'exit_destination_batch_id' => $reason === BullReplacementReason::DEATH ? null : $destinationBatchId,
        ]);

        $previousBatchId = $bull->batch_id;

        if ($reason === BullReplacementReason::DEATH) {
            $bull->batch_id = null;
            $bull->save();

            CaravanMovement::create([
                'company_id'    => $companyId,
                'caravan_id'    => $bull->id,
                'renspa'        => $bull->renspa ?: 'NO_DEFINIDO',
                'type'          => 'TRANSFER',
                'movement_date' => $date,
                'from_batch_id' => $previousBatchId,
                'to_batch_id'   => null,
                'observations'  => "Baja por muerte en potrero durante orden {$serviceOrder->code}",
            ]);

            return;
        }

        if ($destinationBatchId !== null) {
            $bull->batch_id = $destinationBatchId;
            $bull->save();

            CaravanMovement::create([
                'company_id'    => $companyId,
                'caravan_id'    => $bull->id,
                'renspa'        => $bull->renspa ?: 'NO_DEFINIDO',
                'type'          => 'TRANSFER',
                'movement_date' => $date,
                'from_batch_id' => $previousBatchId,
                'to_batch_id'   => $destinationBatchId,
                'observations'  => "Retiro de servicio {$serviceOrder->code} por {$reason->label()}" .
                    ($notes ? ": {$notes}" : ''),
            ]);
        }
    }
}
