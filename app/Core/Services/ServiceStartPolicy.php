<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\BatchEntity;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;

/**
 * Invariants for putting an operational batch into service.
 *
 * Shared by every path that opens a service: "Iniciar servicio" on the batch, the planned
 * DRAFT order and the LSER-01 scanned sheet. A service is an order over an own batch of Cría or
 * Recría chosen by the user; the batch never moves and the females stay where they are. A batch
 * that was only left with the bulls may be of any activity: it happened, so it is recorded.
 */
final class ServiceStartPolicy
{
    /**
     * A batch works one order at a time: an order is over when it is closed with its diagnosis, not
     * when the bulls leave, so one still waiting for its tacto keeps the batch taken. An unplanned
     * exposure only takes it while it lasts.
     *
     * @param array{id: int, code: string, status: string, entry_kind?: string}|null $unclosedOrder the order still open on the batch
     * @param string|null $startingCode the planned order being started, named in the message
     *
     * @throws ServiceOrderDomainException
     */
    public function assertBatchCanStartService(BatchEntity $batch, ?array $unclosedOrder, ServiceEntryKind $kind = ServiceEntryKind::CHOSEN, ?string $startingCode = null): void
    {
        if (!$batch->isOwn()) {
            throw ServiceOrderDomainException::domainError(
                "El lote '{$batch->getName()}' es externo: un servicio sólo se inicia sobre un lote propio."
            );
        }

        // Left with the bulls without planning it: a fact of the field, whatever the activity. Another
        // running order is stopped where the batch is written (one running order per batch).
        if ($kind === ServiceEntryKind::UNPLANNED) {
            return;
        }

        if (!$batch->canBeChosenForService()) {
            throw ServiceOrderDomainException::domainError(
                "El lote '{$batch->getName()}' es de " . ($batch->getActivityName() ?? 'otra actividad')
                    . ': sólo entran a servicio lotes de Cría o de Recría. Si son vaquillonas para servicio, pasalas antes a Recría.'
            );
        }

        if ($unclosedOrder === null) {
            return;
        }

        $code = $unclosedOrder['code'];
        if (($unclosedOrder['entry_kind'] ?? null) === ServiceEntryKind::UNPLANNED->value) {
            throw ServiceOrderDomainException::domainError(
                "El lote '{$batch->getName()}' está con los toros de {$code}, sin planificar. Movelo a otro potrero antes de iniciar " . ($startingCode ?? 'otro servicio') . '.'
            );
        }
        if (in_array($unclosedOrder['status'], [ServiceOrderStatus::DRAFT->value, ServiceOrderStatus::APPROVED->value], true)) {
            throw ServiceOrderDomainException::domainError(
                "El lote '{$batch->getName()}' ya tiene un servicio activo en curso (orden {$code})."
            );
        }

        throw ServiceOrderDomainException::domainError(
            "El lote '{$batch->getName()}' tiene la orden {$code} sin cerrar: cargá su tacto y cerrala antes de iniciar otra."
        );
    }

    /**
     * Resolves which females of the batch are exposed to the service.
     *
     * Natural service exposes every female of the batch: the bulls share the paddock with all of
     * them, so a partial selection would be a fiction. Controlled service and AI can pick a subset.
     *
     * The owner's breeding exclusion only filters a controlled service / AI: the caller passes
     * the eligible females as $batchFemaleIds, and the excluded ones so that picking one of
     * them gets its own message.
     *
     * @param int[] $batchFemaleIds    Serviceable females physically in the batch right now (not pregnant).
     * @param int[]|null $requestedIds Females picked by the operator (controlled service / AI only).
     * @param int[] $excludedFemaleIds Females of the batch the owner excluded from breeding.
     * @return int[]
     *
     * @throws ServiceOrderDomainException
     */
    public function resolveExposedFemales(
        bool $isControlledService,
        array $batchFemaleIds,
        ?array $requestedIds,
        array $excludedFemaleIds = []
    ): array {
        $batchFemaleIds = array_values(array_unique(array_map('intval', $batchFemaleIds)));

        if (!$isControlledService || $requestedIds === null || $requestedIds === []) {
            $exposed = $batchFemaleIds;
        } else {
            $requestedIds = array_values(array_unique(array_map('intval', $requestedIds)));
            $excluded = array_values(array_intersect($requestedIds, array_map('intval', $excludedFemaleIds)));
            if ($excluded !== []) {
                throw ServiceOrderDomainException::domainError(
                    'Hay vientres seleccionados que están excluidos de reproducción (IDs: ' . implode(', ', $excluded) . '). ' .
                    'Habilítelos antes de incluirlos en el servicio.'
                );
            }
            $outside = array_diff($requestedIds, $batchFemaleIds);
            if ($outside !== []) {
                throw ServiceOrderDomainException::domainError(
                    'Hay vientres seleccionados que no están en el lote o ya están preñados (IDs: ' . implode(', ', $outside) . '). ' .
                    'Sólo se sirven vientres vacíos que estén en el lote.'
                );
            }
            $exposed = $requestedIds;
        }

        if ($exposed === []) {
            throw ServiceOrderDomainException::domainError('El lote no cuenta con vientres vacíos disponibles para el servicio.');
        }

        return $exposed;
    }

    /**
     * @param int[] $maleIds
     *
     * @throws ServiceOrderDomainException
     */
    public function assertHasBulls(array $maleIds): void
    {
        if ($maleIds === []) {
            throw ServiceOrderDomainException::domainError('Debe seleccionar al menos un reproductor macho para el servicio.');
        }
    }
}
