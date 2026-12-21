<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Interfaces\IBreedCompositionRepository;

/**
 * The breed of registered animals as the screens and the AI show it: breed, where it comes from,
 * composition and text (D11). One read for many animals.
 */
final class CaravanBreedDescriber
{
    public function __construct(
        private readonly IBreedCompositionRepository $compositions,
        private readonly BreedCompositionPresenter $presenter,
    ) {
    }

    /**
     * @param list<int> $caravanIds
     * @return array<int, array<string, mixed>> by caravan id, see BreedCompositionPresenter::describe()
     */
    public function describe(array $caravanIds): array
    {
        $states = $this->compositions->breedStates($caravanIds);
        $compositions = $this->compositions->forCaravans($caravanIds);
        $sires = $this->compositions->siresOf($caravanIds);
        $bulls = $this->compositions->forCaravans(array_values(array_filter(array_column($sires, 'caravan'))));
        $semen = $this->compositions->forSemenSires(array_values(array_filter(array_column($sires, 'semen'))));

        $described = [];
        foreach ($states as $id => $state) {
            $sire = $sires[$id] ?? null;
            $sireComposition = match (true) {
                $sire === null => null,
                $sire['caravan'] !== null => $bulls[$sire['caravan']] ?? null,
                $sire['semen'] !== null => $semen[$sire['semen']] ?? null,
                default => null,
            };
            $described[$id] = $this->presenter->describe($state['breed_id'], $state['source'], $compositions[$id] ?? null, $sireComposition)
                + ['born_here' => $state['born_here']];
        }

        return $described;
    }
}
