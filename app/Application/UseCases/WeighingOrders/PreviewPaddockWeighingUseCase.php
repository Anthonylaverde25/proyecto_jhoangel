<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Application\DTOs\RegisterPaddockWeighingDTO;
use App\Application\Services\GroupWeighingRecorder;
use App\Application\Services\PaddockWeighingPlanner;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\CategoryAverageWeighing;
use App\Core\ValueObjects\PaddockCategoryWeight;
use App\Core\ValueObjects\WeighingRowSex;

/**
 * A paddock weighing checked and written nowhere, for an AI channel to show before the user says yes:
 * each batch and category with its average now and the one it would receive, what keeps its weights,
 * and a warning when batches weighed together weigh very differently today.
 */
final class PreviewPaddockWeighingUseCase
{
    /** Above this gap between current averages, one shared figure is false for both batches. */
    private const FAR_APART_RATIO = 1.15;

    public function __construct(
        private readonly PaddockWeighingPlanner $planner,
        private readonly GroupWeighingRecorder $recorder,
        private readonly IPaddockRepository $paddocks,
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, untouched: list<array<string, mixed>>, warnings: list<string>}
     *
     * @throws WeighingOrderDomainException
     */
    public function __invoke(RegisterPaddockWeighingDTO $dto): array
    {
        $this->recorder->date($dto->weighingDate);
        $plan = $this->planner->plan($dto);

        $now = [];
        foreach ($this->paddocks->categoryWeightsByBatch($dto->paddockId, $dto->companyId) as $row) {
            $now[$this->key($row->batchId, $row->categoryId, $row->sex)] = $row;
        }

        $rows = [];
        $together = [];
        foreach ($plan['averages'] as $average) {
            $key = $this->key($average->batchId, $average->categoryId, $average->sex);
            $current = $now[$key] ?? null;
            if ($average->sex === null) {
                // The whole category, both sexes together: the rows of each sex are covered too.
                $current ??= $this->bothSexes($now, $average->batchId, $average->categoryId);
                foreach (array_keys($now) as $k) {
                    if (str_starts_with($k, ($average->batchId ?? 0).':'.($average->categoryId ?? 0).':')) {
                        unset($now[$k]);
                    }
                }
            }
            unset($now[$key]);
            $rows[] = [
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
            if ($average->weighedTogether) {
                $together[($average->categoryId ?? 0).':'.($average->sex ?? '')][] = [$average, $current];
            }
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
            'warnings' => array_values(array_filter(array_map(fn (array $group): ?string => $this->farApart($group), $together))),
        ];
    }

    /** @param list<array{0: CategoryAverageWeighing, 1: ?PaddockCategoryWeight}> $group */
    private function farApart(array $group): ?string
    {
        $known = array_filter($group, static fn (array $g): bool => ($g[1]?->averageKg ?? 0) > 0);
        if (count($known) < 2) {
            return null;
        }

        $kgs = array_map(static fn (array $g): float => (float) $g[1]->averageKg, $known);
        if (max($kgs) / min($kgs) <= self::FAR_APART_RATIO) {
            return null;
        }

        $each = implode(' y ', array_map(
            static fn (array $g): string => sprintf('%s %s kg', $g[0]->batchName, number_format((float) $g[1]->averageKg, 0, ',', '.')),
            $known
        ));

        return "{$group[0][0]->label()}: {$each} pesan hoy muy distinto; un solo promedio no describe a ninguno.";
    }

    private function key(?int $batchId, ?int $categoryId, ?string $sex): string
    {
        return ($batchId ?? 0).':'.($categoryId ?? 0).':'.($sex ?? '');
    }

    /**
     * The current average of a category told per sex, weighted by the heads weighed of each.
     *
     * @param  array<string, PaddockCategoryWeight>  $now
     */
    private function bothSexes(array $now, ?int $batchId, ?int $categoryId): ?PaddockCategoryWeight
    {
        $rows = array_filter($now, static fn (PaddockCategoryWeight $r): bool => $r->batchId === $batchId && $r->categoryId === $categoryId);
        if ($rows === []) {
            return null;
        }

        $weighed = array_sum(array_map(static fn (PaddockCategoryWeight $r): int => $r->weighed, $rows));
        $mass = array_sum(array_map(static fn (PaddockCategoryWeight $r): float => $r->weighed * (float) $r->averageKg, $rows));
        $first = reset($rows);

        return new PaddockCategoryWeight(
            $categoryId,
            $first->name,
            array_sum(array_map(static fn (PaddockCategoryWeight $r): int => $r->heads, $rows)),
            $weighed,
            $weighed > 0 ? round($mass / $weighed, 2) : null,
            $batchId,
            $first->batchName,
        );
    }
}
