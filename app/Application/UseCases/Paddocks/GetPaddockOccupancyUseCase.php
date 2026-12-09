<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockEntity;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockOccupancy;
use App\Core\ValueObjects\PaddockOccupant;

/**
 * Every active paddock today: its batches, heads and kg, and how many days it is occupied or resting;
 * plus the own batches that are in no paddock (each one its own space).
 */
final class GetPaddockOccupancyUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    /** @return array{paddocks: list<PaddockOccupancy>, without_paddock: list<PaddockBatch>} */
    public function __invoke(int $companyId): array
    {
        $byPaddock = [];
        foreach ($this->paddocks->occupants($companyId) as $occupant) {
            $byPaddock[$occupant->paddockId][] = $occupant;
        }
        $lastLeft = $this->paddocks->lastLeftOnByPaddock($companyId);

        $rows = array_map(
            fn (PaddockEntity $paddock) => new PaddockOccupancy($paddock, $byPaddock[$paddock->id] ?? [], $lastLeft[$paddock->id] ?? null),
            $this->paddocks->findAll($companyId, onlyActive: true),
        );

        return [
            'paddocks' => $rows,
            // An empty batch has nothing to graze: it is not "a batch without a paddock".
            'without_paddock' => array_values(array_filter(
                $this->paddocks->batchesWithoutPaddock($companyId),
                static fn ($batch): bool => $batch->heads > 0,
            )),
        ];
    }
}
