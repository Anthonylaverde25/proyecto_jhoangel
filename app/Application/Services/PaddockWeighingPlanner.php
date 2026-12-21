<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\RegisterPaddockWeighingDTO;
use App\Core\Enums\BatchWeighingEntry;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Services\PaddockWeightImputation;
use App\Core\ValueObjects\BatchWeighingMeasure;
use App\Core\ValueObjects\CategoryAverageWeighing;
use App\Core\ValueObjects\PaddockWeighingGroup;

/**
 * What a paddock weighing would give, checked against who grazes the paddock today and written
 * nowhere: the screen and an AI channel's review see the same averages the write records.
 */
final class PaddockWeighingPlanner
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly ICaravanRepository $caravans,
        private readonly IAnimalCategoryRepository $categories,
        private readonly PaddockWeightImputation $imputation,
    ) {}

    /**
     * @return array{
     *     weights: array<int, float>,
     *     averages: list<CategoryAverageWeighing>,
     *     batchOf: array<int, int>,
     *     animals: array<int, array{batchId: int, categoryId: ?int, sex: string}>,
     *     measure: BatchWeighingMeasure
     * } weight and batch by caravan id, and the average each batch receives
     *
     * @throws WeighingOrderDomainException
     */
    public function plan(RegisterPaddockWeighingDTO $dto): array
    {
        if ($this->paddocks->findById($dto->paddockId, $dto->companyId) === null) {
            throw WeighingOrderDomainException::domainError('El potrero no existe.', 'PADDOCK_NOT_FOUND');
        }

        $batchNames = [];
        $animals = [];
        foreach ($this->paddocks->batchesIn($dto->paddockId, $dto->companyId) as $batch) {
            $batchNames[$batch->id] = $batch->name;
            // Bulls out on a service are not part of what grazes here.
            foreach ($this->caravans->findResidentAnimalsByBatch($batch->id) as $caravanId => $animal) {
                $animals[$caravanId] = ['batchId' => $batch->id, ...$animal];
            }
        }

        if ($animals === []) {
            throw WeighingOrderDomainException::domainError('El potrero no tiene animales para pesar.', 'EMPTY_PADDOCK');
        }

        $categoryNames = [];
        foreach ($this->categories->all() as $category) {
            $categoryNames[(int) $category->getId()] = $category->getName();
        }

        $fromLoads = $dto->entry === BatchWeighingEntry::LOADS;
        $result = $this->imputation->impute(
            $fromLoads ? PaddockWeighingGroup::fromCages($dto->cages) : $dto->groups,
            $animals,
            $batchNames,
            $categoryNames,
            $fromLoads
        );

        return [
            'weights' => $result['weights'],
            'averages' => $result['averages'],
            'batchOf' => array_map(static fn (array $a): int => $a['batchId'], $animals),
            'animals' => $animals,
            'measure' => $fromLoads
                ? BatchWeighingMeasure::fromLoads(array_column($dto->cages, 'load'), $result['averages'])
                : BatchWeighingMeasure::fromCategoryAverages($result['averages']),
        ];
    }
}
