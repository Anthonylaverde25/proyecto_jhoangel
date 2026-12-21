<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Interfaces\ICaravanWeightRepository;
use App\Core\Services\WeighingSanityPolicy;
use App\Core\ValueObjects\CategoryAverageWeighing;
use App\Core\ValueObjects\PaddockCategoryWeight;
use App\Core\ValueObjects\WeighingRowSex;
use App\Core\ValueObjects\WeightsAroundDay;

/**
 * What a group weighing, of a batch or of a paddock, would change: each row with its average now and
 * the one it would receive, the rows that keep their weights, and what looks odd against the history
 * of its animals. Writes nothing and blocks nothing: the person who weighed decides.
 */
final class GroupWeighingReview
{
    public function __construct(
        private readonly ICaravanWeightRepository $weights,
        private readonly WeighingSanityPolicy $sanity,
    ) {}

    /**
     * @param  list<CategoryAverageWeighing>  $averages  each with its batch and category names
     * @param  list<PaddockCategoryWeight>  $today  every row of the batches weighed, with its current average
     * @param  array<int, array{batchId: int, categoryId: ?int, sex: string}>  $animals  by caravan id
     * @param  bool  $nameBatch  whether a warning says which batch it is about, when several are weighed
     * @return array{rows: list<array<string, mixed>>, untouched: list<array<string, mixed>>, warnings: list<string>, already_recorded: bool}
     */
    public function review(array $averages, array $today, array $animals, string $date, bool $nameBatch = false): array
    {
        $now = [];
        foreach ($today as $row) {
            $now[$this->key($row->batchId, $row->categoryId, $row->sex)] = $row;
        }

        $history = $this->weights->aroundDay(array_keys($animals), $date);
        $rows = [];
        $warnings = [];
        $recorded = 0;

        foreach ($averages as $average) {
            $rows[] = $this->row($average, $this->takeCurrent($now, $average));

            $around = $this->historyOf($average, $animals, $history);
            $group = $nameBatch ? "{$average->batchName} · {$average->label()}" : $average->label();
            array_push($warnings, ...$this->sanity->groupWarnings($group, $average->averageWeight, $date, $around));
            $recorded += $this->isRecorded($average, $around) ? 1 : 0;
        }

        return [
            'rows' => $rows,
            'untouched' => array_values(array_map(static fn (PaddockCategoryWeight $r): array => [
                'batch_id' => $r->batchId,
                'batch_name' => $r->batchName,
                'category_id' => $r->categoryId,
                'category_name' => $r->name,
                'sex' => $r->sex,
                'label' => WeighingRowSex::label($r->name, $r->sex),
                'heads' => $r->heads,
                'current_average_kg' => $r->averageKg,
            ], $now)),
            'warnings' => $warnings,
            'already_recorded' => $averages !== [] && $recorded === count($averages),
        ];
    }

    /** @return array<string, mixed> */
    private function row(CategoryAverageWeighing $average, ?PaddockCategoryWeight $current): array
    {
        return [
            'batch_id' => $average->batchId,
            'batch_name' => $average->batchName,
            'category_id' => $average->categoryId,
            'category_name' => $average->categoryName,
            'sex' => $average->sex,
            'label' => $average->label(),
            'heads' => $average->headCount,
            'current_average_kg' => $current?->averageKg,
            'new_average_kg' => round($average->averageWeight, 2),
            'weighed_together' => $average->weighedTogether,
        ];
    }

    /**
     * The current row this average replaces, taken out of the ones left. An average of both sexes
     * together takes the rows of each sex.
     *
     * @param  array<string, PaddockCategoryWeight>  $now
     */
    private function takeCurrent(array &$now, CategoryAverageWeighing $average): ?PaddockCategoryWeight
    {
        $key = $this->key($average->batchId, $average->categoryId, $average->sex);
        $current = $now[$key] ?? null;
        unset($now[$key]);

        if ($average->sex === null) {
            $sexes = array_filter($now, static fn (PaddockCategoryWeight $r): bool => $r->batchId === $average->batchId && $r->categoryId === $average->categoryId);
            $current ??= $this->bothSexes($sexes);
            $now = array_diff_key($now, $sexes);
        }

        return $current;
    }

    /**
     * The current average of a category told per sex, weighted by the heads weighed of each.
     *
     * @param  array<string, PaddockCategoryWeight>  $rows
     */
    private function bothSexes(array $rows): ?PaddockCategoryWeight
    {
        if ($rows === []) {
            return null;
        }

        $weighed = array_sum(array_map(static fn (PaddockCategoryWeight $r): int => $r->weighed, $rows));
        $mass = array_sum(array_map(static fn (PaddockCategoryWeight $r): float => $r->weighed * (float) $r->averageKg, $rows));
        $first = reset($rows);

        return new PaddockCategoryWeight(
            $first->categoryId,
            $first->name,
            array_sum(array_map(static fn (PaddockCategoryWeight $r): int => $r->heads, $rows)),
            $weighed,
            $weighed > 0 ? round($mass / $weighed, 2) : null,
            $first->batchId,
            $first->batchName,
        );
    }

    /**
     * @param  array<int, array{batchId: int, categoryId: ?int, sex: string}>  $animals
     * @param  array<int, WeightsAroundDay>  $history
     * @return list<WeightsAroundDay> one per animal of the row, empty for one never weighed
     */
    private function historyOf(CategoryAverageWeighing $average, array $animals, array $history): array
    {
        $around = [];
        foreach ($animals as $caravanId => $animal) {
            if ($animal['batchId'] === $average->batchId
                && $animal['categoryId'] === $average->categoryId
                && WeighingRowSex::covers($average->sex, $animal['sex'])) {
                $around[] = $history[$caravanId] ?? new WeightsAroundDay;
            }
        }

        return $around;
    }

    /** @param list<WeightsAroundDay> $around */
    private function isRecorded(CategoryAverageWeighing $average, array $around): bool
    {
        $kg = round($average->averageWeight, 2);

        return $around !== [] && array_filter($around, static fn (WeightsAroundDay $w): bool => $w->sameDayKg !== $kg) === [];
    }

    private function key(?int $batchId, ?int $categoryId, ?string $sex): string
    {
        return ($batchId ?? 0).':'.($categoryId ?? 0).':'.($sex ?? '');
    }
}
