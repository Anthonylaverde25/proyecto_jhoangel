<?php

declare(strict_types=1);

namespace App\Application\UseCases\BirthOrders;

use App\Application\Services\BreedCompositionPresenter;
use App\Application\Services\CalfBreedResolver;
use App\Core\Interfaces\IBreedCompositionRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The breed proposal of many calves at once, before their calving is registered: the birth grid
 * asks for every row and again when a sire changes (3.2).
 */
final class ProposeCalfBreedsUseCase
{
    public function __construct(
        private readonly CalfBreedResolver $resolver,
        private readonly BreedCompositionPresenter $presenter,
        private readonly IBreedCompositionRepository $compositions,
    ) {
    }

    /**
     * @param list<array{mother_id: int, father_id?: int|null, semen_sire_id?: int|null}> $rows
     * @return list<array<string, mixed>> one per row, in the same order, with its index
     *
     * @throws ModelNotFoundException when a mother is not of the company
     */
    public function __invoke(array $rows, int $companyId, string $birthDate): array
    {
        $motherIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['mother_id'], $rows)));
        $mothers = $this->compositions->breedStates($motherIds);
        $ofCompany = array_filter($mothers, static fn (array $state): bool => $state['company_id'] === $companyId);
        if (count($ofCompany) !== count($motherIds)) {
            throw new ModelNotFoundException('Mother not found.');
        }

        $proposals = $this->resolver->forBirths($rows, $companyId, $birthDate);

        $described = [];
        foreach ($rows as $index => $row) {
            $described[] = ['index' => $index, 'mother_id' => (int) $row['mother_id']] + $this->presenter->describeProposal($proposals[$index]);
        }

        return $described;
    }
}
