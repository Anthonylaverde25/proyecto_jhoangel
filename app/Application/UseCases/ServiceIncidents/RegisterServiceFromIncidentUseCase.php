<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceIncidents;

use App\Application\DTOs\ServiceOrders\RegisteredBullStayDTO;
use App\Application\DTOs\ServiceOrders\RegisterServiceOrdersDTO;
use App\Application\UseCases\ServiceOrders\RegisterServiceOrdersUseCase;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceMethod;
use App\Core\Enums\ServiceOrderIncidentStatus;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\ValueObjects\SireEntry;
use Illuminate\Support\Facades\DB;

/**
 * «Registrar como servicio» (P13/P16): the user declares that an unplanned crossing was a service,
 * or that a conception outside its service came from a service never recorded. It reuses the
 * registered orders (P8) marked as unplanned, prefilled from the incident; nothing is created
 * unless the user asks. From then on exposure, tacto, paternity and the sanitary alert treat it
 * as any other service.
 *
 * - Crossing: one order per batch of the crossing, with its females then and the bulls, placed in
 *   the paddock where it happened. The incident is attached to the first order and resolved.
 * - Conception outside the service: an order for that female and the bulls the user names; her
 *   current pregnancy moves to it with those bulls as candidate sires.
 */
final class RegisterServiceFromIncidentUseCase
{
    public function __construct(
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly ICaravanRepository $caravans,
        private readonly RegisterServiceOrdersUseCase $register,
    ) {
    }

    /**
     * @param list<int>|null $batchIds null = the batches of the crossing
     * @param list<int>|null $bullIds null = the bulls of the crossing
     * @return list<ServiceOrderEntity>
     *
     * @throws ServiceOrderDomainException
     * @throws \App\Core\Exceptions\ServiceOrderSheetException with the cells of the registration
     */
    public function __invoke(int $incidentId, int $companyId, int $userId, string $startDate, string $endDate, ?array $batchIds = null, ?array $bullIds = null): array
    {
        $incident = $this->incidents->find($incidentId, $companyId)
            ?? throw ServiceOrderDomainException::domainError('La novedad no existe.');
        if ($incident['status'] !== ServiceOrderIncidentStatus::OPEN->value) {
            throw ServiceOrderDomainException::domainError('La novedad ya está resuelta.');
        }
        $type = ServiceOrderIncidentType::tryFrom($incident['type']);
        if (!in_array('REGISTER_SERVICE', $type?->actions() ?? [], true)) {
            throw ServiceOrderDomainException::domainError('Esta novedad no se resuelve registrando un servicio.');
        }

        $crossing = $type === ServiceOrderIncidentType::UNPLANNED_CROSSING;
        $meta = $incident['metadata'];
        $bullIds = array_values(array_map('intval', $bullIds ?? ($crossing ? (array) ($meta['bull_ids'] ?? []) : [])));
        if ($bullIds === []) {
            throw ServiceOrderDomainException::domainError('Indicá los toros que estuvieron con los vientres.');
        }

        $femaleId = $incident['female_caravan_id'];
        $lots = [];
        if ($crossing) {
            $females = [];
            foreach ((array) ($meta['female_batches'] ?? []) as $row) {
                $females[(int) $row['id']] = array_map('intval', (array) $row['female_ids']);
            }
            foreach ($batchIds ?? array_keys($females) as $batchId) {
                $lots[] = $this->lot((int) $batchId, $females[(int) $batchId] ?? $this->places->femaleIdsInBatch((int) $batchId, $companyId), $bullIds, $startDate, $endDate);
            }
        } else {
            $batchId = $batchIds[0] ?? ($femaleId !== null ? $this->caravans->findById($femaleId)?->getBatchId() : null)
                ?? throw ServiceOrderDomainException::domainError('Indicá el lote en el que estuvo con los toros.');
            $lots[] = $this->lot((int) $batchId, [(int) $femaleId], $bullIds, $startDate, $endDate);
        }

        return DB::transaction(function () use ($incident, $companyId, $userId, $startDate, $endDate, $lots, $crossing, $femaleId, $bullIds): array {
            $orders = ($this->register)(new RegisterServiceOrdersDTO(
                companyId: $companyId,
                userId: $userId,
                serviceMethod: ServiceMethod::NATURAL,
                startDate: $startDate,
                endDate: $endDate,
                observations: $crossing ? 'Exposición no planificada: cruce registrado como servicio.' : 'Exposición no planificada: servicio registrado para explicar una preñez.',
                lots: $lots,
                unplanned: true,
                bullsStayInTheirBatch: true,
                pregnantFemaleIds: $crossing ? [] : [(int) $femaleId],
            ));
            $codes = implode(', ', array_map(static fn (ServiceOrderEntity $order): string => $order->getCode(), $orders));

            if ($crossing) {
                foreach ($orders as $order) {
                    if ($incident['paddock_id'] !== null) {
                        $locationId = $this->places->openLocation((int) $order->getId(), $companyId, $incident['paddock_id'], $startDate, PaddockStaySource::MANUAL, $userId);
                        $this->places->closeLocation($locationId, $companyId, $endDate);
                    }
                }
                $this->incidents->attachToOrder($incident['id'], (int) $orders[0]->getId());
            } else {
                $this->movePregnancy((int) $femaleId, (int) $orders[0]->getId(), $bullIds);
            }

            $this->incidents->resolve($incident['id'], "Registrado como servicio: {$codes}.", $userId);

            return $orders;
        });
    }

    /**
     * @param list<int> $femaleIds
     * @param list<int> $bullIds
     * @return array{batch_id: int, female_caravan_ids: list<int>, bulls: list<RegisteredBullStayDTO>}
     */
    private function lot(int $batchId, array $femaleIds, array $bullIds, string $startDate, string $endDate): array
    {
        $bulls = [];
        foreach ($bullIds as $bullId) {
            // The bulls never left their own batch: the crossing happened in the paddock.
            $home = $this->caravans->findById($bullId)?->getBatchId() ?? 0;
            $bulls[] = new RegisteredBullStayDTO($bullId, $home, $startDate, $endDate, $home);
        }

        return ['batch_id' => $batchId, 'female_caravan_ids' => array_values($femaleIds), 'bulls' => $bulls];
    }

    /** @param list<int> $bullIds */
    private function movePregnancy(int $femaleId, int $orderId, array $bullIds): void
    {
        $caravan = $this->caravans->findById($femaleId);
        $gestation = $caravan?->getActiveGestation();
        if ($caravan === null || $gestation === null) {
            return;
        }
        $sole = count($bullIds) === 1;
        $gestation->reassignToService($orderId, array_map(
            fn (int $bullId): SireEntry => new SireEntry($bullId, $this->caravans->findById($bullId)?->getIdentification()->getValue() ?? '', $sole),
            $bullIds
        ));
        $this->caravans->save($caravan);
    }
}
