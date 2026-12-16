<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\ServiceEntryKind;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Services\PaddockOccupancyPolicy;
use App\Core\ValueObjects\Place\PlaceBatch;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;
use App\Core\ValueObjects\Place\PlaceSnapshot;

/**
 * The place review as the user reads it: the questions with the answers given, what is still
 * missing, what will happen with each answer and how many females the bulls will have. Written here
 * so the screen, the assistant, WhatsApp and MCP say the same.
 */
final class ServiceOutcomeDescriber
{
    public function __construct(
        private readonly PaddockOccupancyPolicy $policy,
        private readonly IPaddockRepository $paddocks,
        private readonly IBatchRepository $batches,
        private readonly JoinableServices $services,
    ) {
    }

    /**
     * @param array{snapshot: PlaceSnapshot, groups: list<PlaceGroup>, plan: ServicePlacePlan, missing: array<string, string>, given_up: list<array{batch_id: int, place: string, plan: array<string, mixed>}>} $read
     * @param list<PlaceDecision> $decisions
     * @param int $bulls how many bulls the service has
     * @param string|null $orderCode the running order a move brings batches to; null = the service being started
     * @return array{groups: list<array<string, mixed>>, missing: array<string, string>, notices: list<string>, outcome: list<string>, exposure: array{bulls: int, females: int}}
     */
    public function describe(array $read, array $decisions, int $bulls, int $companyId, ?string $orderCode = null): array
    {
        $byGroup = [];
        foreach ($decisions as $decision) {
            $byGroup[$decision->group] = $decision;
        }

        return [
            'groups' => array_map(static fn (PlaceGroup $g): array => $g->toArray($byGroup[$g->key] ?? null), $read['groups']),
            'missing' => $read['missing'],
            'notices' => array_values(array_map(
                static fn (PlaceGroup $g): string => $g->message,
                array_filter($read['groups'], static fn (PlaceGroup $g): bool => $g->severity === PlaceGroup::INFO && in_array($g->kind, [PlaceGroup::OTHER_ORDER, PlaceGroup::BYSTANDERS, PlaceGroup::PLAN_BULL, PlaceGroup::HEIFER_WEIGHT], true))
            )),
            'outcome' => $this->outcome($read['snapshot'], $read['groups'], $read['plan'], $companyId, $orderCode, $read['given_up']),
            'exposure' => ['bulls' => $bulls + $this->bullsJoining($read['given_up'], $read['plan'], $read['snapshot']), 'females' => $this->exposedFemales($read['snapshot'], $read['plan'])],
        ];
    }

    /**
     * @param list<PlaceGroup> $groups
     * @param list<array{batch_id: int, place: string, plan: array<string, mixed>}> $givenUp
     * @return list<string>
     */
    private function outcome(PlaceSnapshot $place, array $groups, ServicePlacePlan $plan, int $companyId, ?string $orderCode, array $givenUp): array
    {
        $day = date('d/m', (int) strtotime($place->date));
        $service = $orderCode !== null ? "al servicio {$orderCode}" : 'al servicio';
        $entering = [];
        foreach ($place->batches as $batch) {
            // In a move the batches already served are not news.
            if ($orderCode === null ? in_array($batch->id, $plan->servedBatchIds, true) : $batch->included) {
                $entering[] = $batch->name;
            }
        }

        $lines = [];
        if ($entering !== []) {
            $lines[] = self::names($entering) . (count($entering) === 1 ? ' entra ' : ' entran ') . "{$service} desde el {$day}.";
        }
        foreach ($groups as $group) {
            $name = (string) $group->batchName;
            $count = count($group->caravans);
            if (isset($plan->moves[(int) $group->batchId]) && $group->kind === PlaceGroup::OTHER_BATCH) {
                $lines[] = $this->moved($name, $plan->moves[(int) $group->batchId], $day, $companyId);
            } elseif (isset($plan->setAside[$group->key])) {
                $target = $this->batches->findById($plan->setAside[$group->key]['batch_id'])?->getName() ?? 'otro lote';
                $lines[] = ($count === 1 ? '1 no apta' : "{$count} no aptas") . " de {$name} " . ($count === 1 ? 'pasa' : 'pasan') . " a {$target}.";
            } elseif (in_array((int) $group->batchId, $plan->acceptedBatchIds, true) && $group->kind === PlaceGroup::OTHER_BATCH) {
                $lines[] = "{$name} queda con los toros, sin planificar" . match (true) {
                    $count === 0 => '.',
                    $count === 1 => ': su hembra se revisa en el tacto.',
                    default => ": sus {$count} hembras se revisan en el tacto.",
                };
            } elseif (in_array($group->key, array_column($plan->accepted, 'group'), true)) {
                $lines[] = ($count === 1 ? '1 no apta' : "{$count} no aptas") . " de {$name} " . ($count === 1 ? 'queda' : 'quedan') . ' con los toros.';
            }
        }
        foreach ($plan->heifers as $row) {
            $lines[] = HeiferDestinationReview::sentence($row);
        }
        foreach ($givenUp as $row) {
            $lines[] = PlannedServiceReview::sentence($row, $this->batches->findById($row['batch_id'])?->getName() ?? 'El lote', $plan->planBullIds);
        }

        return $lines;
    }

    /**
     * Planned bulls the user sends to this place (the ones that go elsewhere serve there).
     *
     * @param list<array{batch_id: int, place: string, plan: array<string, mixed>}> $givenUp
     */
    private function bullsJoining(array $givenUp, ServicePlacePlan $plan, PlaceSnapshot $place): int
    {
        $here = [];
        foreach ($givenUp as $row) {
            if ($row['place'] === $place->placeName()) {
                array_push($here, ...array_column($row['plan']['bulls'], 'id'));
            }
        }

        return count(array_intersect($here, $plan->planBullIds));
    }

    /** @param array{batch_id: int, paddock_id: int, entry: ?ServiceEntryKind} $move */
    private function moved(string $name, array $move, string $day, int $companyId): string
    {
        $paddock = $this->paddocks->findById($move['paddock_id'], $companyId)?->name ?? 'otro potrero';
        $service = array_values($this->services->in($move['paddock_id'], $companyId))[0] ?? null;

        return "{$name} pasa a {$paddock} el {$day}" . match (true) {
            $service === null || $move['entry'] === null => '.',
            $move['entry'] === ServiceEntryKind::CHOSEN => " y entra al servicio {$service->getCode()}.",
            default => " y queda con los toros de {$service->getCode()}, sin planificar.",
        };
    }

    /** The females the bulls will have: of the batches in the service and of the ones left with them. */
    private function exposedFemales(PlaceSnapshot $place, ServicePlacePlan $plan): int
    {
        $aside = array_merge([], ...array_column($plan->setAside, 'caravan_ids'));
        $withBulls = [...$plan->servedBatchIds, ...$plan->acceptedBatchIds];
        $females = [];
        foreach ($place->batches as $batch) {
            if (in_array($batch->id, $withBulls, true)) {
                array_push($females, ...array_column($this->policy->exposableFemales($batch), 'id'));
            }
        }

        return count(array_diff($females, $aside));
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . " y {$last}";
    }
}
