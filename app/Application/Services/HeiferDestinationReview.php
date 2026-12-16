<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\HeiferDestination;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServicePlaceException;
use App\Core\Interfaces\ICategoryChangeRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\HeiferDestinationPolicy;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;

/**
 * «¿Qué destino tienen ahora?»: heifers that go to a service with another destination on record, or
 * with none. Asked per batch that enters by decision, with no answer suggested. The answer given
 * when planning stands on the day it starts, unless heifers that were not there have come since.
 */
final class HeiferDestinationReview
{
    private const NAMED = 5;

    public function __construct(
        private readonly PlaceBatchReader $placeBatches,
        private readonly HeiferDestinationPolicy $policy,
        private readonly ReplacementHeifers $replacement,
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly ICategoryChangeRepository $categoryChanges,
    ) {
    }

    /**
     * @param list<int> $batchIds the batches that enter by decision
     * @param list<PlaceDecision> $decisions
     * @param int|null $plannedOrderId the planned order that starts or is edited
     * @param bool $planning nothing starts yet: the answer is kept, and an earlier one can be changed
     * @param list<int> $leavingIds females taken out of their batch before the service
     * @param list<int>|null $onlyIds the females picked one by one
     * @return array{groups: list<PlaceGroup>, missing: array<string, string>, heifers: array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}>, answers: array<string, PlaceDecision>}
     */
    public function read(array $batchIds, array $decisions, string $date, int $companyId, ?int $plannedOrderId = null, bool $planning = false, array $leavingIds = [], ?array $onlyIds = null): array
    {
        $result = ['groups' => [], 'missing' => [], 'heifers' => [], 'answers' => []];
        if ($batchIds === []) {
            return $result;
        }
        $given = [];
        foreach ($decisions as $decision) {
            if (($batchId = $decision->batchIn('heifers')) !== null) {
                $given[$batchId] = $decision;
            }
        }
        $plan = $plannedOrderId !== null ? $this->orders->findById($plannedOrderId, $companyId) : null;
        $plan = $plan?->getStatus() === ServiceOrderStatus::PLANNED ? $plan : null;
        $kept = $plan !== null ? $this->places->heiferDestinationsOf((int) $plan->getId(), $companyId) : [];
        $plannedFemales = $plan?->getFemaleCaravanIds() ?? [];

        foreach ($this->placeBatches->read($batchIds, $batchIds, $companyId, $plannedOrderId) as $batch) {
            $heifers = $this->policy->heifers($batch, $leavingIds, $onlyIds);
            $light = $this->weightNotice($batch, $heifers);
            if ($light !== null) {
                $result['groups'][] = $light;
            }
            $asked = $this->policy->asked($batch, $heifers);
            if ($asked === []) {
                continue;
            }

            $key = "heifers:{$batch->id}";
            $ids = array_map(static fn (PlaceAnimal $a): int => $a->id, $asked);
            $before = $kept[$batch->id] ?? null;
            $new = $before !== null && !$planning ? array_diff($ids, $plannedFemales) : [];
            $answer = $given[$batch->id] ?? ($before !== null && $new === [] ? new PlaceDecision($key, self::action($before)) : null);

            // Answered when planning and nobody new: it stands, and nothing is asked again.
            if ($before === null || $new !== [] || $planning) {
                $result['groups'][] = $this->question($key, $batch, $asked, count($heifers), count($new));
            }
            if ($answer === null) {
                $result['missing'][$key] = "Elegí qué destino tienen ahora las vaquillonas de {$batch->name}.";
                continue;
            }
            $destination = self::destination($answer);
            if ($destination === null) {
                $result['missing'][$key] = "Esa respuesta no corresponde: elegí qué destino tienen ahora las vaquillonas de {$batch->name}.";
                continue;
            }
            $result['answers'][$key] = $answer;
            if ($destination === HeiferDestination::REPLACEMENT && !$planning && ($problem = $this->laterChange($asked, $date)) !== null) {
                $result['missing'][$key] = $problem;
                continue;
            }
            $result['heifers'][$batch->id] = [
                'destination' => $destination,
                'caravan_ids' => $ids,
                'batch_name' => $batch->name,
                'type_changes' => $destination === HeiferDestination::REPLACEMENT && $this->replacement->typeAfter($batch, $ids, $leavingIds) !== null,
            ];
        }

        return $result;
    }

    /**
     * @param list<int> $batchIds
     * @param list<PlaceDecision> $decisions
     * @param list<int>|null $onlyIds
     * @return array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}> by batch
     *
     * @throws ServicePlaceException under place_decisions.heifers:{batch}
     */
    public function settle(array $batchIds, array $decisions, string $date, int $companyId, ?int $plannedOrderId = null, bool $planning = false, ?array $onlyIds = null): array
    {
        $read = $this->read($batchIds, $decisions, $date, $companyId, $plannedOrderId, $planning, [], $onlyIds);
        if ($read['missing'] !== []) {
            throw self::unanswered($read['missing']);
        }

        return $read['heifers'];
    }

    /**
     * A batch that enters a running service without its answer (a path that asked nothing).
     *
     * @throws ServicePlaceException
     */
    public function assertNothingToAsk(PlaceBatch $batch): void
    {
        if ($this->policy->asked($batch, $this->policy->heifers($batch)) !== []) {
            throw self::unanswered(["heifers:{$batch->id}" => "Elegí qué destino tienen ahora las vaquillonas de {$batch->name}."]);
        }
    }

    /**
     * The same shape the place review gives, for a service whose place is not asked about: one
     * planned, an insemination or a controlled one.
     *
     * @param array{groups: list<PlaceGroup>, missing: array<string, string>, heifers: array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}>, answers: array<string, PlaceDecision>} $read
     * @return array{groups: list<array<string, mixed>>, missing: array<string, string>, notices: list<string>, outcome: list<string>}
     */
    public static function describe(array $read, bool $planning): array
    {
        return [
            'groups' => array_map(static fn (PlaceGroup $g): array => $g->toArray($read['answers'][$g->key] ?? null), $read['groups']),
            'missing' => $read['missing'],
            'notices' => array_values(array_map(
                static fn (PlaceGroup $g): string => $g->message,
                array_filter($read['groups'], static fn (PlaceGroup $g): bool => $g->severity === PlaceGroup::INFO)
            )),
            'outcome' => array_values(array_map(static fn (array $row): string => self::sentence($row, $planning), $read['heifers'])),
        ];
    }

    /** @param array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool} $row */
    public static function sentence(array $row, bool $planning = false): string
    {
        $count = count($row['caravan_ids']);
        $who = ($count === 1 ? '1 vaquillona' : "{$count} vaquillonas") . " de {$row['batch_name']}";
        if ($row['destination'] === HeiferDestination::UNDECIDED) {
            return "{$who} " . ($count === 1 ? 'sigue igual' : 'siguen igual') . ': su destino se decide después del tacto.';
        }

        return ($planning ? "El día que empiece, {$who} " : "{$who} ") . ($count === 1 ? 'pasa' : 'pasan') . ' a Reposición'
            . ($row['type_changes'] ? ' y el lote queda como «Vientres de Reposición».' : '.');
    }

    public static function destination(PlaceDecision $decision): ?HeiferDestination
    {
        return match ($decision->action) {
            PlaceGroup::TO_REPLACEMENT => HeiferDestination::REPLACEMENT,
            PlaceGroup::DECIDE_LATER => HeiferDestination::UNDECIDED,
            default => null,
        };
    }

    private static function action(HeiferDestination $destination): string
    {
        return $destination === HeiferDestination::REPLACEMENT ? PlaceGroup::TO_REPLACEMENT : PlaceGroup::DECIDE_LATER;
    }

    /** @param list<PlaceAnimal> $asked */
    private function question(string $key, PlaceBatch $batch, array $asked, int $heifers, int $new): PlaceGroup
    {
        $count = count($asked);
        $one = $count === 1;
        $who = $count < $heifers
            ? "{$count} de las {$heifers} vaquillonas de {$batch->name}"
            : ($one ? "1 vaquillona de {$batch->name}" : "{$count} vaquillonas de {$batch->name}");
        $had = $this->policy->hadAnotherDestination($batch, $asked)
            ? ($one ? 'tenía otro destino: engorde o venta' : 'tenían otro destino: engorde o venta')
            : ($one ? 'no tiene un destino registrado' : 'no tienen un destino registrado');

        return new PlaceGroup(
            $key,
            PlaceGroup::HEIFERS,
            PlaceGroup::DECIDE,
            $batch->id,
            $batch->name,
            "{$who} {$had}. ¿Qué destino " . ($one ? 'tiene' : 'tienen') . ' ahora?',
            array_map(static fn (PlaceAnimal $a): array => ['id' => $a->id, 'tag' => $a->tag], $asked),
            [PlaceGroup::TO_REPLACEMENT, PlaceGroup::DECIDE_LATER],
            null,
            ['heifers' => $count],
            $new === 0 ? null : 'Se pregunta de nuevo porque ' . ($new === 1 ? 'llegó 1 vaquillona' : "llegaron {$new} vaquillonas") . ' después de planificar.'
        );
    }

    /** @param list<PlaceAnimal> $heifers */
    private function weightNotice(PlaceBatch $batch, array $heifers): ?PlaceGroup
    {
        $minimum = $heifers !== [] ? $this->replacement->minimumWeight() : null;
        if ($minimum === null) {
            return null;
        }
        $light = count(array_filter($heifers, static fn (PlaceAnimal $a): bool => $a->weight !== null && $a->weight < $minimum));
        $unweighed = count(array_filter($heifers, static fn (PlaceAnimal $a): bool => $a->weight === null));
        $parts = array_filter([
            $light > 0 ? ($light === 1 ? '1 pesa' : "{$light} pesan") . ' menos de ' . number_format($minimum, 0, ',', '.') . ' kg' : null,
            $unweighed > 0 ? ($unweighed === 1 ? '1 no tiene' : "{$unweighed} no tienen") . ' peso' : null,
        ]);

        return $parts === [] ? null : new PlaceGroup(
            "heifer_weight:{$batch->id}",
            PlaceGroup::HEIFER_WEIGHT,
            PlaceGroup::INFO,
            $batch->id,
            $batch->name,
            "Vaquillonas de {$batch->name}: " . implode(' y ', $parts) . '.'
        );
    }

    /** @param list<PlaceAnimal> $asked */
    private function laterChange(array $asked, string $date): ?string
    {
        $later = $this->categoryChanges->changedAfter(array_map(static fn (PlaceAnimal $a): int => $a->id, $asked), $date);
        if ($later === []) {
            return null;
        }
        $tags = array_values(array_map(static fn (PlaceAnimal $a): string => $a->tag, array_filter($asked, static fn (PlaceAnimal $a): bool => in_array($a->id, $later, true))));
        $others = count($tags) - self::NAMED;

        return 'No pueden pasar a Reposición con fecha ' . date('d/m/Y', (int) strtotime($date)) . ': '
            . implode(', ', array_slice($tags, 0, self::NAMED)) . ($others > 0 ? " y {$others} más" : '')
            . (count($tags) === 1 ? ' tiene' : ' tienen') . ' un cambio de categoría posterior. Resolvelo antes en su ficha, o elegí decidirlo después del tacto.';
    }

    /** @param array<string, string> $missing */
    private static function unanswered(array $missing): ServicePlaceException
    {
        $errors = [];
        foreach ($missing as $key => $message) {
            $errors["place_decisions.{$key}"] = [$message];
        }

        return ServicePlaceException::many($errors);
    }
}
