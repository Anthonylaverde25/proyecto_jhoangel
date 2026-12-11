<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\ValueObjects\CategoryAverageWeighing;
use App\Core\ValueObjects\PaddockWeighingGroup;
use App\Core\ValueObjects\WeighingRowSex;

/**
 * Turns a paddock weighing into a weight per caravan and an average per batch.
 *
 * The rule of a batch weighing holds group by group: an average reaches only its category, and only
 * when it covers every head of it in the batches it names. A batch that is not in the paddock, or a
 * category of a batch named in two groups, is refused: nobody can say which average it received.
 */
final class PaddockWeightImputation
{
    /**
     * @param  PaddockWeighingGroup[]  $groups
     * @param  array<int, array{batchId: int, categoryId: ?int, sex: string}>  $animals  the resident animals in possession of the paddock's batches, by caravan id
     * @param  array<int, string>  $batchNames  the batches in the paddock today: batch id => name
     * @param  array<int, string>  $categoryNames  category id => name
     * @param  bool  $fromLoads  whether the groups come from cages, for the message
     * @return array{weights: array<int, float>, averages: list<CategoryAverageWeighing>}
     *
     * @throws WeighingOrderDomainException
     */
    public function impute(array $groups, array $animals, array $batchNames, array $categoryNames, bool $fromLoads): array
    {
        $weights = [];
        $averages = [];
        $seen = [];

        foreach ($groups as $group) {
            $categoryName = $categoryNames[$group->categoryId ?? 0] ?? null;
            $category = WeighingRowSex::label($categoryName, $group->sex);
            $average = round($group->averageWeight, 2);
            $heads = 0;
            $perBatch = [];

            foreach ($group->batchIds as $batchId) {
                if (! isset($batchNames[$batchId])) {
                    throw WeighingOrderDomainException::domainError('Uno de los lotes ya no está en el potrero. Volvé a abrir la pesada.', 'BATCH_NOT_IN_PADDOCK');
                }

                $caravanIds = array_keys(array_filter(
                    $animals,
                    static fn (array $a): bool => $a['batchId'] === $batchId
                        && $a['categoryId'] === $group->categoryId
                        && WeighingRowSex::covers($group->sex, $a['sex'])
                ));
                if ($caravanIds === []) {
                    throw WeighingOrderDomainException::domainError("{$batchNames[$batchId]} no tiene {$category}.", 'BATCH_WITHOUT_CATEGORY');
                }

                // Twice the same row, or the whole category next to one of its sexes: two averages for one animal.
                if (array_intersect_key($seen, array_flip($caravanIds)) !== []) {
                    throw WeighingOrderDomainException::domainError("{$category} de {$batchNames[$batchId]} está cargado dos veces.", 'DUPLICATE_GROUP');
                }
                $seen += array_fill_keys($caravanIds, true);

                $heads += count($caravanIds);
                $perBatch[$batchId] = $caravanIds;
            }

            if ($heads !== $group->headCount) {
                throw $this->coverageMismatch($group, $heads, $category, $batchNames, $fromLoads);
            }

            foreach ($perBatch as $batchId => $caravanIds) {
                $weights += array_fill_keys($caravanIds, $average);
                $averages[] = new CategoryAverageWeighing(
                    $group->categoryId,
                    count($caravanIds),
                    $average,
                    $categoryName,
                    $batchId,
                    $batchNames[$batchId],
                    $group->isWeighedTogether(),
                    $group->sex,
                );
            }
        }

        return ['weights' => $weights, 'averages' => $averages];
    }

    /** @param array<int, string> $batchNames */
    private function coverageMismatch(PaddockWeighingGroup $group, int $inBatches, string $category, array $batchNames, bool $fromLoads): WeighingOrderDomainException
    {
        $heads = $group->headCount;
        $difference = abs($inBatches - $heads);
        $source = $fromLoads ? 'Las jaulas suman' : 'El pesaje declara';
        $where = implode(' y ', array_map(static fn (int $id): string => $batchNames[$id], $group->batchIds));
        $has = $group->isWeighedTogether() ? 'tienen' : 'tiene';
        $hint = $heads < $inBatches
            ? "Faltan {$difference}: pesalas o revisá el conteo."
            : "Sobran {$difference}: revisá el conteo.";

        return WeighingOrderDomainException::domainError(
            "{$source} {$heads} cabezas de {$category} y {$where} {$has} {$inBatches}. {$hint}",
            'GROUP_COVERAGE_MISMATCH'
        );
    }
}
