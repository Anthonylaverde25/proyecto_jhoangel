<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockCategoryWeight;

/**
 * What a paddock weighing is written down against: each category of each batch grazing it today,
 * with its heads and current average.
 */
final class GetPaddockWeighingCompositionUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {}

    /**
     * @return list<PaddockCategoryWeight>
     *
     * @throws WeighingOrderDomainException
     */
    public function __invoke(int $paddockId, int $companyId): array
    {
        if ($this->paddocks->findById($paddockId, $companyId) === null) {
            throw WeighingOrderDomainException::domainError('El potrero no existe.', 'PADDOCK_NOT_FOUND');
        }

        return $this->paddocks->categoryWeightsByBatch($paddockId, $companyId);
    }
}
