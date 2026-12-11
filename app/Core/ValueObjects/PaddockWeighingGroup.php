<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Exceptions\WeighingOrderDomainException;

/**
 * One group that went over the scale in a paddock weighing: one category of one batch, or of
 * several batches weighed together, with the heads it covers and their average.
 */
final readonly class PaddockWeighingGroup
{
    private const MAX_AVERAGE_KG = 1200.0;

    /**
     * @param  list<int>  $batchIds
     *
     * @throws WeighingOrderDomainException
     */
    public function __construct(
        public ?int $categoryId,
        public array $batchIds,
        public int $headCount,
        public float $averageWeight,
        public ?string $sex = null,
    ) {
        WeighingRowSex::check($sex);

        if ($batchIds === []) {
            throw WeighingOrderDomainException::domainError('Indicá de qué lote es cada fila.', 'GROUP_WITHOUT_BATCH');
        }

        if ($headCount < 1) {
            throw WeighingOrderDomainException::domainError('Indicá cuántas cabezas se pesaron.', 'AVERAGE_WITHOUT_HEADS');
        }

        if ($averageWeight <= 0 || $averageWeight > self::MAX_AVERAGE_KG) {
            throw WeighingOrderDomainException::domainError(
                'El promedio tiene que estar entre 0 y '.(int) self::MAX_AVERAGE_KG." kg/cab (se recibió {$averageWeight}).",
                'AVERAGE_OUT_OF_RANGE'
            );
        }
    }

    /**
     * The groups the cages make: the cages of one category and the same batches add up to one
     * average, weighted by the heads of each cage.
     *
     * @param  list<array{load: CageGroupWeighing, batchIds: list<int>}>  $cages
     * @return list<self>
     *
     * @throws WeighingOrderDomainException
     */
    public static function fromCages(array $cages): array
    {
        $byGroup = [];
        foreach ($cages as $cage) {
            $batchIds = array_values(array_unique($cage['batchIds']));
            sort($batchIds);
            $byGroup[($cage['load']->categoryId ?? '').'|'.($cage['load']->sex ?? '').'|'.implode(',', $batchIds)][] = [$cage['load'], $batchIds];
        }

        return array_values(array_map(static function (array $group): self {
            $heads = array_sum(array_map(static fn (array $c): int => $c[0]->headCount, $group));
            $net = array_sum(array_map(static fn (array $c): float => $c[0]->netWeight(), $group));

            return new self($group[0][0]->categoryId, $group[0][1], $heads, $net / $heads, $group[0][0]->sex);
        }, $byGroup));
    }

    public function isWeighedTogether(): bool
    {
        return count($this->batchIds) > 1;
    }
}
