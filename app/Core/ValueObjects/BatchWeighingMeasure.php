<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\BatchWeighingEntry;
use App\Core\Exceptions\WeighingOrderDomainException;

/**
 * What the scale said about a batch: the loads one by one, or the average of each category weighed.
 * All reduce to the same two facts, heads and net mass; the entry is kept so the order records what
 * was actually written down, not a load nobody weighed.
 *
 * A paddock weighing is the same measure over several batches: each average names its batch, and
 * its loads come with the average each batch received, since a cage may carry several batches.
 */
final readonly class BatchWeighingMeasure
{
    private const MAX_AVERAGE_KG = 1200.0;

    /**
     * @param CageGroupWeighing[] $loads
     * @param CategoryAverageWeighing[] $categoryAverages
     */
    private function __construct(
        public BatchWeighingEntry $entry,
        public int $headCount,
        public float $netWeight,
        public array $loads = [],
        public array $categoryAverages = [],
    ) {
    }

    /**
     * @param CageGroupWeighing[] $loads
     * @param CategoryAverageWeighing[] $averagesByBatch what each batch received, for a paddock weighing
     *
     * @throws WeighingOrderDomainException
     */
    public static function fromLoads(array $loads, array $averagesByBatch = []): self
    {
        if ($loads === []) {
            throw WeighingOrderDomainException::domainError('Cargá al menos una jaula.', 'NO_GROUPS');
        }

        $heads = array_sum(array_map(static fn (CageGroupWeighing $g): int => $g->headCount, $loads));
        $net = array_sum(array_map(static fn (CageGroupWeighing $g): float => $g->netWeight(), $loads));

        return new self(BatchWeighingEntry::LOADS, $heads, $net, array_values($loads), array_values($averagesByBatch));
    }

    /**
     * @param CategoryAverageWeighing[] $averages
     *
     * @throws WeighingOrderDomainException
     */
    public static function fromCategoryAverages(array $averages): self
    {
        if ($averages === []) {
            throw WeighingOrderDomainException::domainError('Cargá el promedio de al menos una categoría.', 'NO_CATEGORY_AVERAGES');
        }

        $keys = array_map(static fn (CategoryAverageWeighing $a): string => ($a->batchId ?? '') . ':' . ($a->categoryId ?? '') . ':' . ($a->sex ?? ''), $averages);
        if (count($keys) !== count(array_unique($keys))) {
            throw WeighingOrderDomainException::domainError('Cada categoría se carga una sola vez.', 'DUPLICATE_CATEGORY_AVERAGE');
        }

        $heads = array_sum(array_map(static fn (CategoryAverageWeighing $a): int => $a->headCount, $averages));
        $net = array_sum(array_map(static fn (CategoryAverageWeighing $a): float => $a->netWeight(), $averages));

        return new self(BatchWeighingEntry::BY_CATEGORY, $heads, $net, categoryAverages: array_values($averages));
    }

    /**
     * @throws WeighingOrderDomainException
     */
    public static function fromAverage(int $headCount, float $averageWeight): self
    {
        if ($headCount < 1) {
            throw WeighingOrderDomainException::domainError('Indicá cuántas cabezas se pesaron.', 'AVERAGE_WITHOUT_HEADS');
        }

        if ($averageWeight <= 0 || $averageWeight > self::MAX_AVERAGE_KG) {
            throw WeighingOrderDomainException::domainError(
                "El promedio tiene que estar entre 0 y " . (int) self::MAX_AVERAGE_KG . " kg/cab (se recibió {$averageWeight}).",
                'AVERAGE_OUT_OF_RANGE'
            );
        }

        return new self(BatchWeighingEntry::AVERAGE, $headCount, $averageWeight * $headCount);
    }

    /**
     * The average each category weighed receives, whichever way it was written down. Several loads
     * of one category make one average, weighted by the heads of each load.
     *
     * @return CategoryAverageWeighing[]
     *
     * @throws WeighingOrderDomainException
     */
    public function averagesByCategory(): array
    {
        if ($this->entry !== BatchWeighingEntry::LOADS || $this->categoryAverages !== []) {
            return $this->categoryAverages;
        }

        $byCategory = [];
        foreach ($this->loads as $load) {
            $byCategory[($load->categoryId ?? 0) . ':' . ($load->sex ?? '')][] = $load;
        }

        return array_map(static function (array $loads): CategoryAverageWeighing {
            $heads = array_sum(array_map(static fn (CageGroupWeighing $l): int => $l->headCount, $loads));
            $net = array_sum(array_map(static fn (CageGroupWeighing $l): float => $l->netWeight(), $loads));

            return new CategoryAverageWeighing($loads[0]->categoryId, $heads, $net / $heads, $loads[0]->categoryName, sex: $loads[0]->sex);
        }, array_values($byCategory));
    }

    /**
     * The part of a paddock weighing that one batch received: its averages, and the cages that
     * carried it, alone or together with other batches of the same category.
     */
    public function forBatch(int $batchId): self
    {
        $averages = array_values(array_filter(
            $this->categoryAverages,
            static fn (CategoryAverageWeighing $a): bool => $a->batchId === $batchId
        ));
        $rows = array_map(static fn (CategoryAverageWeighing $a): string => ($a->categoryId ?? '') . ':' . ($a->sex ?? ''), $averages);
        $loads = array_values(array_filter(
            $this->loads,
            static fn (CageGroupWeighing $l): bool => $l->batchId === $batchId
                || ($l->batchId === null && in_array(($l->categoryId ?? '') . ':' . ($l->sex ?? ''), $rows, true))
        ));

        return new self(
            $this->entry,
            array_sum(array_map(static fn (CategoryAverageWeighing $a): int => $a->headCount, $averages)),
            array_sum(array_map(static fn (CategoryAverageWeighing $a): float => $a->netWeight(), $averages)),
            $loads,
            $averages,
        );
    }

    public function averageWeight(): float
    {
        return $this->netWeight / $this->headCount;
    }
}
