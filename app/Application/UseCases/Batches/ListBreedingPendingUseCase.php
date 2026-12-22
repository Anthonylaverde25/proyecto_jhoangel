<?php

declare(strict_types=1);

namespace App\Application\UseCases\Batches;

use App\Core\Interfaces\IBreedingStepRepository;

/**
 * The Recría batches with females whose place is Cría: pregnant ones of a service already closed (or
 * of none, bought pregnant) and ones that calved there. Computed on read: once they pass, are sold or
 * are kept for sale, they are no longer pending.
 */
final class ListBreedingPendingUseCase
{
    public function __construct(private readonly IBreedingStepRepository $steps)
    {
    }

    /**
     * @return list<array{batch_id: int, batch_name: string, pregnant: int, calved: int, for_sale: int}>
     */
    public function __invoke(int $companyId, ?int $batchId = null): array
    {
        $batches = $this->steps->growingBatches($companyId, $batchId);
        if ($batches === []) {
            return [];
        }

        $ids = array_keys($batches);
        $pregnant = $this->steps->decidablePregnant($ids, $companyId);
        $forSale = $this->steps->keptForSaleAmong($pregnant, $companyId);
        $calved = $this->steps->calvedIn($ids, $companyId);
        $batchOf = $this->steps->batchOf([...$pregnant, ...$calved], $companyId);
        $count = static fn (array $females, int $id): int => count(array_filter($females, static fn (int $f): bool => ($batchOf[$f] ?? null) === $id));

        $rows = array_map(static fn (int $id): array => [
            'batch_id' => $id,
            'batch_name' => $batches[$id],
            'pregnant' => $count(array_values(array_diff($pregnant, $forSale)), $id),
            'calved' => $count($calved, $id),
            'for_sale' => $count($forSale, $id),
        ], $ids);

        return array_values(array_filter($rows, static fn (array $r): bool => $r['pregnant'] + $r['calved'] + $r['for_sale'] > 0));
    }
}
