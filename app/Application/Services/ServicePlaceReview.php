<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\UseCases\Paddocks\MoveBatchToPaddockUseCase;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\BatchDoesNotTakeCategoryException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Exceptions\ServicePlaceException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Interfaces\IServicePlaceReader;
use App\Core\Services\PaddockOccupancyPolicy;
use App\Core\Services\ServiceStartPolicy;
use App\Core\ValueObjects\Place\PlaceBatch;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;
use App\Core\ValueObjects\Place\PlaceSnapshot;
use App\Core\ValueObjects\ServicePlaceChoice;

/**
 * The «Revisión del lugar» step of a natural service (analysis 03 §3, P12): what stands where the
 * bulls go out, and the user's decision per group carried out at the start.
 *
 * Reading builds the place as it is on the start day; settling checks every decision and its
 * destination before anything moves; carrying out sets the unfit females aside and moves the other
 * batches, inside the start's transaction, so nothing is left half done.
 */
final class ServicePlaceReview
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServicePlaceReader $reader,
        private readonly IBatchRepository $batches,
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly ServiceStartPolicy $startPolicy,
        private readonly PaddockOccupancyPolicy $policy,
        private readonly CaravanBatchRelocation $relocation,
        private readonly MoveBatchToPaddockUseCase $moveBatch,
    ) {
    }

    /**
     * @param list<int> $servedBatchIds the first one is the batch the order starts from
     * @param list<int> $bullIds
     * @return array{snapshot: PlaceSnapshot, groups: list<PlaceGroup>}
     */
    public function read(array $servedBatchIds, ServicePlaceChoice $choice, string $date, int $companyId, array $bullIds, ?int $orderId = null): array
    {
        $snapshot = $this->snapshot($servedBatchIds, $choice, $date, $companyId, $bullIds, $orderId);

        return ['snapshot' => $snapshot, 'groups' => $this->policy->review($snapshot)];
    }

    /**
     * Checks the decisions against the place: every group answered with a valid option and a valid
     * destination. Moves nothing.
     *
     * @param list<int> $servedBatchIds
     * @param list<int> $bullIds
     * @param list<PlaceDecision> $decisions
     *
     * @throws ServicePlaceException under place_decisions.{group key}
     */
    public function settle(array $servedBatchIds, ServicePlaceChoice $choice, string $date, int $companyId, array $bullIds, array $decisions, ?int $orderId = null): ServicePlacePlan
    {
        $byGroup = [];
        foreach ($decisions as $decision) {
            $byGroup[$decision->group] = $decision;
        }
        // A batch included becomes a served batch: its own unfit females are reviewed as such.
        $included = [];
        foreach ($decisions as $decision) {
            if ($decision->action === PlaceGroup::INCLUDE && preg_match('/^batch:(\d+)$/', $decision->group, $m) === 1) {
                $included[] = (int) $m[1];
            }
        }
        $served = array_values(array_unique([...$servedBatchIds, ...$included]));

        $read = $this->read($served, $choice, $date, $companyId, $bullIds, $orderId);
        $snapshot = $read['snapshot'];
        $errors = $this->policy->unresolved($read['groups'], $decisions);

        $plan = new ServicePlacePlan($served, $snapshot->paddockId);
        foreach ($read['groups'] as $group) {
            $decision = $byGroup[$group->key] ?? null;
            if ($decision === null || isset($errors[$group->key]) || $group->severity !== PlaceGroup::DECIDE) {
                continue;
            }
            $problem = match ($decision->action) {
                PlaceGroup::SET_ASIDE => $this->setAside($group, $decision, $plan, $snapshot, $companyId),
                PlaceGroup::MOVE => $this->move($group, $decision, $plan, $snapshot, $companyId),
                PlaceGroup::ACCEPT => $this->accept($group, $decision, $plan),
                default => null,
            };
            if ($problem !== null) {
                $errors[$group->key] = $problem;
            }
        }

        if ($errors !== []) {
            throw ServicePlaceException::many(array_combine(
                array_map(static fn (string $key): string => "place_decisions.{$key}", array_keys($errors)),
                array_map(static fn (string $message): array => [$message], array_values($errors))
            ));
        }

        return $plan;
    }

    /**
     * Sets the unfit females aside and moves the other batches, on the start day.
     *
     * @throws ServicePlaceException a destination batch that does not take a female
     */
    public function carryOut(ServicePlacePlan $plan, string $date, int $companyId, ?int $userId): void
    {
        foreach ($plan->setAside as $key => $move) {
            try {
                $this->relocation->relocate($move['caravan_ids'], $companyId, $move['batch_id'], $date, 'Apartada de los toros al iniciar el servicio.', $userId);
            } catch (BatchDoesNotTakeCategoryException $e) {
                throw ServicePlaceException::on("place_decisions.{$key}", $e->getMessage());
            }
        }
        foreach ($plan->moves as $move) {
            ($this->moveBatch)($move['batch_id'], $move['paddock_id'], $date, $companyId, $userId, PaddockStaySource::SERVICE_START);
        }
    }

    /**
     * Leaves a note on the order of every group left with the bulls on purpose.
     */
    public function recordAccepted(ServicePlacePlan $plan, int $orderId, int $companyId, ?int $userId): void
    {
        foreach ($plan->accepted as $accepted) {
            $tags = implode(', ', array_column($accepted['caravans'], 'tag'));
            $this->incidents->raise(
                $companyId,
                $orderId,
                null,
                ServiceOrderIncidentType::UNWANTED_EXPOSURE,
                "Quedaron con los toros a pedido del usuario: {$tags}." . ($accepted['reason'] !== null ? " Motivo: {$accepted['reason']}" : ''),
                [
                    'group' => $accepted['group'],
                    'batch_id' => $accepted['batch_id'],
                    'caravan_ids' => array_column($accepted['caravans'], 'id'),
                    'reason' => $accepted['reason'],
                ],
                $userId
            );
        }
    }

    private function setAside(PlaceGroup $group, PlaceDecision $decision, ServicePlacePlan $plan, PlaceSnapshot $place, int $companyId): ?string
    {
        if ($decision->destinationBatchId === null) {
            return 'Elegí a qué lote van las hembras apartadas.';
        }
        if (in_array($decision->destinationBatchId, $plan->servedBatchIds, true)) {
            return 'Ese lote es del servicio: las hembras seguirían con los toros.';
        }
        $destination = $this->batches->findById($decision->destinationBatchId);
        if ($destination === null || !$destination->isActive() || $destination->isSystem() || !$destination->isOwn()) {
            return 'El lote elegido para apartarlas no existe o no está activo.';
        }
        if ($place->paddockId !== null && $this->paddocks->openStayOf($decision->destinationBatchId, $companyId)?->paddockId === $place->paddockId) {
            return "{$destination->getName()} está en {$place->placeName()}: las hembras seguirían con los toros.";
        }

        $plan->setAside[$group->key] = [
            'caravan_ids' => array_column($group->caravans, 'id'),
            'batch_id' => $decision->destinationBatchId,
        ];

        return null;
    }

    private function move(PlaceGroup $group, PlaceDecision $decision, ServicePlacePlan $plan, PlaceSnapshot $place, int $companyId): ?string
    {
        if ($decision->destinationPaddockId === null) {
            return "Elegí a qué potrero va {$group->batchName}.";
        }
        if ($decision->destinationPaddockId === $place->paddockId) {
            return "{$group->batchName} ya está en {$place->placeName()}: elegí otro potrero.";
        }
        if ($this->paddocks->findById($decision->destinationPaddockId, $companyId)?->isActive !== true) {
            return 'El potrero elegido no existe o está archivado.';
        }

        $plan->moves[] = ['batch_id' => (int) $group->batchId, 'paddock_id' => $decision->destinationPaddockId];

        return null;
    }

    private function accept(PlaceGroup $group, PlaceDecision $decision, ServicePlacePlan $plan): ?string
    {
        $plan->accepted[] = [
            'group' => $group->key,
            'batch_id' => $group->batchId,
            'caravans' => $group->caravans,
            'reason' => $decision->reason,
        ];
        // Another batch left with the bulls is served from that day: it moves with them and its
        // females are checked at the tacto like the rest.
        if ($group->kind === PlaceGroup::OTHER_BATCH && $group->batchId !== null) {
            $plan->acceptedBatchIds[] = $group->batchId;
        }

        return null;
    }

    /**
     * @param list<int> $servedBatchIds
     * @param list<int> $bullIds
     */
    private function snapshot(array $servedBatchIds, ServicePlaceChoice $choice, string $date, int $companyId, array $bullIds, ?int $orderId): PlaceSnapshot
    {
        $paddockId = $this->paddockOf($choice, $servedBatchIds[0], $companyId);
        $paddock = $paddockId !== null ? $this->paddocks->findById($paddockId, $companyId) : null;

        $batchIds = $servedBatchIds;
        if ($paddockId !== null) {
            foreach ($this->paddocks->batchesIn($paddockId, $companyId) as $occupant) {
                if ($occupant->canOccupyAPaddock() && !in_array($occupant->id, $batchIds, true)) {
                    $batchIds[] = $occupant->id;
                }
            }
        }

        $otherOrderCode = null;
        if ($paddockId !== null && ($other = $this->places->orderInPaddock($paddockId, $companyId)) !== null && $other !== $orderId) {
            $otherOrderCode = $this->orders->findById($other, $companyId)?->getCode() ?? "#{$other}";
        }

        $animals = $this->reader->animalsOf($batchIds, $companyId);
        $batches = [];
        foreach ($batchIds as $batchId) {
            $batches[] = $this->batch($batchId, in_array($batchId, $servedBatchIds, true), $animals[$batchId] ?? [], $companyId, $orderId);
        }

        return new PlaceSnapshot($paddockId, $paddock?->name, $otherOrderCode, $date, $batches, array_values(array_map('intval', $bullIds)));
    }

    /** @param list<\App\Core\ValueObjects\Place\PlaceAnimal> $animals */
    private function batch(int $batchId, bool $served, array $animals, int $companyId, ?int $orderId): PlaceBatch
    {
        $entity = $this->batches->findById($batchId)
            ?? throw ServiceOrderDomainException::domainError("El lote con ID {$batchId} no existe.");

        $canBeServed = true;
        try {
            $this->startPolicy->assertBatchCanStartService($entity, $this->orders->findUnclosedOrderOnBatch($batchId, $orderId));
        } catch (ServiceOrderDomainException) {
            $canBeServed = false;
        }

        return new PlaceBatch(
            id: $batchId,
            name: $entity->getName(),
            served: $served,
            quarantine: $this->paddocks->findBatch($batchId, $companyId)?->isQuarantine() ?? false,
            breedingBatch: $entity->isOwn() && $entity->isCria(),
            canBeServed: $canBeServed,
            activityName: $entity->getActivityName(),
            animals: $animals,
        );
    }

    private function paddockOf(ServicePlaceChoice $choice, int $mainBatchId, int $companyId): ?int
    {
        if ($choice->unregistered) {
            return null;
        }
        if ($choice->paddockId !== null) {
            if ($this->paddocks->findById($choice->paddockId, $companyId)?->isActive !== true) {
                throw ServiceOrderDomainException::domainError('El potrero elegido no existe o está archivado.', 'PADDOCK_NOT_FOUND');
            }

            return $choice->paddockId;
        }

        return $this->paddocks->openStayOf($mainBatchId, $companyId)?->paddockId;
    }
}
