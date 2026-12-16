<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\UseCases\Paddocks\MoveBatchToPaddockUseCase;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\BatchDoesNotTakeCategoryException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Exceptions\ServicePlaceException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\PaddockOccupancyPolicy;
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
        private readonly IBatchRepository $batches,
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly PaddockOccupancyPolicy $policy,
        private readonly CaravanBatchRelocation $relocation,
        private readonly MoveBatchToPaddockUseCase $moveBatch,
        private readonly PlaceBatchReader $placeBatches,
        private readonly JoinableServices $services,
        private readonly PlannedServiceReview $plannedServices,
        private readonly HeiferDestinationReview $heifers,
    ) {
    }

    /**
     * What stands where the bulls go out, the questions it opens and what each answer given so far
     * leads to. An answer may open another question (the unfit females of a batch that enters, the
     * bulls of the paddock another one is moved to), so every call reads the place again.
     *
     * @param list<int> $servedBatchIds the first one is the batch the order starts from
     * @param list<int> $bullIds
     * @param list<PlaceDecision> $decisions the answers given so far
     * @param PlaceEncounter|null $encounter a move: only the batches that meet the bulls are asked about
     * @return array{snapshot: PlaceSnapshot, groups: list<PlaceGroup>, plan: ServicePlacePlan, missing: array<string, string>, given_up: list<array{batch_id: int, place: string, plan: array<string, mixed>}>}
     */
    public function read(array $servedBatchIds, ServicePlaceChoice $choice, string $date, int $companyId, array $bullIds, array $decisions = [], ?int $orderId = null, ?PlaceEncounter $encounter = null): array
    {
        $byGroup = [];
        $included = [];
        foreach ($decisions as $decision) {
            $byGroup[$decision->group] = $decision;
            if ($decision->action === PlaceGroup::INCLUDE && ($batchId = $decision->batchIn('batch')) !== null) {
                $included[] = $batchId;
            }
        }

        $snapshot = $this->snapshot($servedBatchIds, $choice, $date, $companyId, $bullIds, $orderId, $included, $encounter?->arrivingBatchIds ?? []);
        $groups = $this->policy->review($snapshot);
        if ($encounter !== null) {
            $groups = array_values(array_filter(
                $groups,
                static fn (PlaceGroup $g): bool => $g->severity === PlaceGroup::DECIDE && in_array($g->batchId, $encounter->newcomerBatchIds, true)
            ));
        }
        $groups = $this->withEntriesElsewhere($groups, $byGroup, $snapshot, $companyId);

        // A batch that enters becomes one of the service's: its own unfit females are reviewed as such.
        $entering = array_map(static fn (PlaceBatch $b): int => $b->id, array_filter($snapshot->batches, static fn (PlaceBatch $b): bool => $b->included));
        $plan = new ServicePlacePlan(array_values(array_unique([...$servedBatchIds, ...$entering])), $snapshot->paddockId);

        // A batch that enters gives up its own planned service: each of its bulls is asked about.
        $givenUp = $this->plannedServices->read(
            $encounter === null ? $plan->servedBatchIds : array_values($entering),
            $this->enteringElsewhere($groups, $byGroup, $companyId),
            $orderId,
            $snapshot->placeName(),
            $date,
            $companyId
        );
        $groups = $this->withPlanBulls($groups, $givenUp);

        $missing = $this->policy->unresolved($groups, $decisions);
        foreach ($groups as $group) {
            $decision = $byGroup[$group->key] ?? null;
            if ($decision === null || isset($missing[$group->key]) || $group->severity !== PlaceGroup::DECIDE) {
                continue;
            }
            if (($bullId = PlannedServiceReview::bullGoing($decision)) !== null) {
                $plan->planBullIds[] = $bullId;
            }
            $problem = $group->kind === PlaceGroup::ENTRY_ELSEWHERE
                ? $plan->enterElsewhere((int) $group->batchId, $decision->action === PlaceGroup::INCLUDE ? ServiceEntryKind::CHOSEN : ServiceEntryKind::UNPLANNED)
                : match ($decision->action) {
                    PlaceGroup::SET_ASIDE => $this->setAside($group, $decision, $plan, $snapshot, $companyId),
                    PlaceGroup::MOVE => $this->move($group, $decision, $plan, $snapshot, $companyId),
                    PlaceGroup::ACCEPT => $this->accept($group, $decision, $plan),
                    default => null,
                };
            if ($problem !== null) {
                $missing[$group->key] = $problem;
            }
        }

        // What the heifers of each batch that enters are for, here and where another one is moved to.
        $heifers = $this->heifers->read(
            [...($encounter === null ? $plan->servedBatchIds : array_values($entering)), ...array_keys($this->enteringElsewhere($groups, $byGroup, $companyId))],
            $decisions,
            $date,
            $companyId,
            $encounter === null ? $orderId : null,
            leavingIds: array_merge([], ...array_values(array_column($plan->setAside, 'caravan_ids')))
        );
        $plan->heifers = $heifers['heifers'];
        $groups = self::withHeifers($groups, $heifers['groups']);

        return ['snapshot' => $snapshot, 'groups' => $groups, 'plan' => $plan, 'missing' => $missing + $heifers['missing'], 'given_up' => $givenUp];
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
    public function settle(array $servedBatchIds, ServicePlaceChoice $choice, string $date, int $companyId, array $bullIds, array $decisions, ?int $orderId = null, ?PlaceEncounter $encounter = null): ServicePlacePlan
    {
        $read = $this->read($servedBatchIds, $choice, $date, $companyId, $bullIds, $decisions, $orderId, $encounter);
        if ($read['missing'] !== []) {
            throw ServicePlaceException::many(array_combine(
                array_map(static fn (string $key): string => "place_decisions.{$key}", array_keys($read['missing'])),
                array_map(static fn (string $message): array => [$message], array_values($read['missing']))
            ));
        }

        return $read['plan'];
    }

    /**
     * Sets the unfit females aside and moves the other batches, on the start day.
     *
     * @throws ServicePlaceException a destination batch that does not take a female
     */
    public function carryOut(
        ServicePlacePlan $plan,
        string $date,
        int $companyId,
        ?int $userId,
        string $note = 'Apartada de los toros al iniciar el servicio.',
        PaddockStaySource $source = PaddockStaySource::SERVICE_START,
    ): void {
        foreach ($plan->setAside as $key => $move) {
            try {
                $this->relocation->relocate($move['caravan_ids'], $companyId, $move['batch_id'], $date, $note, $userId);
            } catch (BatchDoesNotTakeCategoryException $e) {
                throw ServicePlaceException::on("place_decisions.{$key}", $e->getMessage());
            }
        }
        foreach ($plan->moves as $move) {
            ($this->moveBatch)(
                $move['batch_id'],
                $move['paddock_id'],
                $date,
                $companyId,
                $userId,
                $source,
                answers: ServiceEntryAnswers::of($move['batch_id'], $move['entry'], $plan->planBullIds, $plan->heifers)
            );
        }
    }

    /**
     * Leaves a note on the order of the unfit females of a chosen batch left with the bulls on
     * purpose. A whole batch left without planning it needs none: the order says it by itself.
     */
    public function recordAccepted(ServicePlacePlan $plan, int $orderId, int $companyId, ?int $userId): void
    {
        // Where it happened: the service moves on and the paddock holds other batches later.
        $paddock = $plan->paddockId !== null ? $this->paddocks->findById($plan->paddockId, $companyId) : null;
        $where = $paddock !== null ? " en {$paddock->name}" : '';

        foreach ($plan->accepted as $accepted) {
            if (in_array($accepted['batch_id'], $plan->acceptedBatchIds, true)) {
                continue;
            }
            $tags = implode(', ', array_column($accepted['caravans'], 'tag'));
            $this->incidents->raise(
                $companyId,
                $orderId,
                null,
                ServiceOrderIncidentType::UNWANTED_EXPOSURE,
                "Quedaron con los toros{$where} a pedido del usuario: {$tags}." . ($accepted['reason'] !== null ? " Motivo: {$accepted['reason']}" : ''),
                [
                    'group' => $accepted['group'],
                    'batch_id' => $accepted['batch_id'],
                    'caravan_ids' => array_column($accepted['caravans'], 'id'),
                    'reason' => $accepted['reason'],
                ],
                $userId,
                $plan->paddockId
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
        $paddock = $this->paddocks->findById($decision->destinationPaddockId, $companyId);
        if ($paddock?->isActive !== true) {
            return 'El potrero elegido no existe o está archivado.';
        }
        if (count($this->services->in($decision->destinationPaddockId, $companyId)) > 1) {
            return "En {$paddock->name} hay más de un servicio junto: elegí otro potrero.";
        }

        $plan->moves[(int) $group->batchId] = ['batch_id' => (int) $group->batchId, 'paddock_id' => $decision->destinationPaddockId, 'entry' => null];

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
     * «Los muevo» to a paddock where another service runs: the batch leaves these bulls and meets
     * those, so the same question is asked again for that paddock, right after its own.
     *
     * @param list<PlaceGroup> $groups
     * @param array<string, PlaceDecision> $byGroup
     * @return list<PlaceGroup>
     */
    private function withEntriesElsewhere(array $groups, array $byGroup, PlaceSnapshot $place, int $companyId): array
    {
        $result = [];
        foreach ($groups as $group) {
            $result[] = $group;
            $decision = $byGroup[$group->key] ?? null;
            if ($group->kind !== PlaceGroup::OTHER_BATCH
                || $decision?->action !== PlaceGroup::MOVE
                || $decision->destinationPaddockId === null
                || $decision->destinationPaddockId === $place->paddockId) {
                continue;
            }
            $service = $this->plannedServices->serviceIn($decision->destinationPaddockId, $companyId);
            if ($service === null) {
                continue;
            }
            $paddock = $this->paddocks->findById($decision->destinationPaddockId, $companyId);
            $result[] = new PlaceGroup(
                "entry:{$group->batchId}",
                PlaceGroup::ENTRY_ELSEWHERE,
                PlaceGroup::DECIDE,
                $group->batchId,
                $group->batchName,
                "En {$paddock?->name} están los toros de {$service->getCode()}: {$group->batchName} va a quedar con ellos.",
                $group->caravans,
                array_values(array_diff($group->options, [PlaceGroup::MOVE])),
                null,
                $group->counts,
                $group->note
            );
        }

        return $result;
    }

    /**
     * The batches moved out that enter the service of the paddock they go to.
     *
     * @param list<PlaceGroup> $groups
     * @param array<string, PlaceDecision> $byGroup
     * @return array<int, array{order: \App\Core\Entities\ServiceOrderEntity, place: string}> by batch
     */
    private function enteringElsewhere(array $groups, array $byGroup, int $companyId): array
    {
        $entering = [];
        foreach ($groups as $group) {
            $paddockId = ($byGroup["batch:{$group->batchId}"] ?? null)?->destinationPaddockId;
            if ($group->kind !== PlaceGroup::ENTRY_ELSEWHERE || ($byGroup[$group->key] ?? null)?->action !== PlaceGroup::INCLUDE || $paddockId === null) {
                continue;
            }
            $service = $this->plannedServices->serviceIn($paddockId, $companyId);
            if ($service !== null) {
                $entering[(int) $group->batchId] = ['order' => $service, 'place' => $this->paddocks->findById($paddockId, $companyId)?->name ?? 'ese potrero'];
            }
        }

        return $entering;
    }

    /**
     * The bulls of each plan given up, right after the question of the batch that gives it up.
     *
     * @param list<PlaceGroup> $groups
     * @param list<array{batch_id: int, place: string, plan: array<string, mixed>}> $givenUp
     * @return list<PlaceGroup>
     */
    private function withPlanBulls(array $groups, array $givenUp): array
    {
        foreach ($givenUp as $row) {
            $at = null;
            $name = '';
            foreach ($groups as $i => $group) {
                if ($group->batchId === $row['batch_id'] && in_array($group->kind, [PlaceGroup::OTHER_BATCH, PlaceGroup::ENTRY_ELSEWHERE], true)) {
                    $at = $i + 1;
                    $name = (string) $group->batchName;
                }
            }
            if ($at !== null) {
                array_splice($groups, $at, 0, $this->plannedServices->questions($row, $name));
            }
        }

        return array_values($groups);
    }

    /**
     * Each batch's heifers right after its other questions.
     *
     * @param list<PlaceGroup> $groups
     * @param list<PlaceGroup> $heifers
     * @return list<PlaceGroup>
     */
    private static function withHeifers(array $groups, array $heifers): array
    {
        foreach ($heifers as $question) {
            $at = count($groups);
            foreach ($groups as $i => $group) {
                if ($group->batchId === $question->batchId) {
                    $at = $i + 1;
                }
            }
            array_splice($groups, $at, 0, [$question]);
        }

        return array_values($groups);
    }

    /**
     * @param list<int> $servedBatchIds
     * @param list<int> $bullIds
     * @param list<int> $includedBatchIds other batches the user said enter the service
     * @param list<int> $arrivingBatchIds batches that come to the place with a move
     */
    private function snapshot(array $servedBatchIds, ServicePlaceChoice $choice, string $date, int $companyId, array $bullIds, ?int $orderId, array $includedBatchIds, array $arrivingBatchIds): PlaceSnapshot
    {
        $paddockId = $this->paddockOf($choice, $servedBatchIds[0] ?? null, $companyId);
        $paddock = $paddockId !== null ? $this->paddocks->findById($paddockId, $companyId) : null;

        $batchIds = array_values(array_unique([...$servedBatchIds, ...$arrivingBatchIds]));
        if ($paddockId !== null) {
            foreach ($this->paddocks->batchesIn($paddockId, $companyId) as $occupant) {
                // Batches served by another order stay in it (a juntada): this review does not ask about them.
                $servedBy = $this->places->runningOrderServing($occupant->id, $companyId);
                if ($servedBy !== null && $servedBy !== $orderId) {
                    continue;
                }
                if ($occupant->canOccupyAPaddock() && !in_array($occupant->id, $batchIds, true)) {
                    $batchIds[] = $occupant->id;
                }
            }
        }

        $otherOrderCode = null;
        if ($paddockId !== null && ($other = $this->places->orderInPaddock($paddockId, $companyId)) !== null && $other !== $orderId) {
            $otherOrderCode = $this->orders->findById($other, $companyId)?->getCode() ?? "#{$other}";
        }

        $batches = $this->placeBatches->read($batchIds, $servedBatchIds, $companyId, $orderId, $includedBatchIds, $arrivingBatchIds);

        return new PlaceSnapshot($paddockId, $paddock?->name, $otherOrderCode, $date, $batches, array_values(array_map('intval', $bullIds)));
    }

    private function paddockOf(ServicePlaceChoice $choice, ?int $mainBatchId, int $companyId): ?int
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

        return $mainBatchId === null ? null : $this->paddocks->openStayOf($mainBatchId, $companyId)?->paddockId;
    }
}
