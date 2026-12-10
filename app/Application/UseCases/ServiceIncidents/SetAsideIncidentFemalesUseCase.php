<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceIncidents;

use App\Application\Services\CaravanBatchRelocation;
use App\Core\Enums\ServiceOrderIncidentStatus;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\BatchDoesNotTakeCategoryException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * «Apartarlas» (P12): the females of an incident that should not be with the bulls leave the
 * served batch for a batch away from them. Their exposure ends on that day (the movement closes
 * it) and the incident is resolved. Females that already left are not moved again.
 */
final class SetAsideIncidentFemalesUseCase
{
    public function __construct(
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IPaddockRepository $paddocks,
        private readonly IBatchRepository $batches,
        private readonly ICaravanRepository $caravans,
        private readonly CaravanBatchRelocation $relocation,
    ) {
    }

    /**
     * @return list<string> the tags set aside
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $orderId, int $incidentId, int $companyId, ?int $userId, int $destinationBatchId, string $date): array
    {
        $incident = $this->incidents->find($incidentId, $companyId);
        if ($incident === null || $incident['service_order_id'] !== $orderId) {
            throw ServiceOrderDomainException::domainError('La novedad no existe en esta orden.');
        }
        if ($incident['status'] !== ServiceOrderIncidentStatus::OPEN->value) {
            throw ServiceOrderDomainException::domainError('La novedad ya está resuelta.');
        }
        if (!in_array('SET_ASIDE', ServiceOrderIncidentType::tryFrom($incident['type'])?->actions() ?? [], true)) {
            throw ServiceOrderDomainException::domainError('Esta novedad no tiene hembras para apartar.');
        }
        $order = $this->orders->findById($orderId, $companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');

        $served = array_map(static fn ($row): int => $row->batchId, $this->places->runningBatchesOf($orderId, $companyId));
        $this->assertAway($destinationBatchId, $served, $orderId, $companyId);

        $stillThere = [];
        $tags = [];
        foreach (array_map('intval', (array) ($incident['metadata']['caravan_ids'] ?? [])) as $caravanId) {
            $caravan = $this->caravans->findById($caravanId);
            if ($caravan !== null && in_array($caravan->getBatchId(), $served, true)) {
                $stillThere[] = $caravanId;
                $tags[] = $caravan->getIdentification()->getValue();
            }
        }

        $destination = $this->batches->findById($destinationBatchId)?->getName() ?? "#{$destinationBatchId}";
        $day = date('d/m/Y', (int) strtotime($date));

        DB::transaction(function () use ($stillThere, $tags, $companyId, $destinationBatchId, $date, $userId, $order, $incidentId, $destination, $day): void {
            if ($stillThere !== []) {
                try {
                    $this->relocation->relocate($stillThere, $companyId, $destinationBatchId, $date, "Apartadas del servicio {$order->getCode()}", $userId);
                } catch (BatchDoesNotTakeCategoryException $e) {
                    throw ServiceOrderDomainException::domainError($e->getMessage());
                }
            }
            $this->incidents->resolve(
                $incidentId,
                $stillThere === []
                    ? "Ya no estaban con los toros el {$day}."
                    : 'Apartadas a ' . $destination . " el {$day}: " . implode(', ', $tags) . '.',
                $userId
            );
        });

        return $tags;
    }

    /** @param list<int> $served */
    private function assertAway(int $batchId, array $served, int $orderId, int $companyId): void
    {
        $batch = $this->batches->findById($batchId);
        if ($batch === null || !$batch->isActive() || !$batch->isOwn()) {
            throw ServiceOrderDomainException::domainError('El lote elegido no existe o no está activo.');
        }
        if (in_array($batchId, $served, true) || $this->places->runningOrderServing($batchId, $companyId) !== null) {
            throw ServiceOrderDomainException::domainError("{$batch->getName()} está en servicio: elegí un lote lejos de los toros.");
        }
        $place = $this->places->currentLocationOf($orderId, $companyId)?->paddockId;
        if ($place !== null && $this->paddocks->openStayOf($batchId, $companyId)?->paddockId === $place) {
            $name = $this->paddocks->findById($place, $companyId)?->name ?? 'el potrero del servicio';
            throw ServiceOrderDomainException::domainError("{$batch->getName()} está en {$name}, con los toros: elegí un lote de otro potrero.");
        }
    }
}
