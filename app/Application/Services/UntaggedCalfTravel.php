<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Interfaces\ICaravanLineageRepository;
use App\Core\Interfaces\ICaravanRepository;

/**
 * A calf at foot without its tag is told by its mother, so it moves only with her: what needs the
 * tag is parting them. Asked by every movement between batches before moving.
 */
final class UntaggedCalfTravel
{
    public function __construct(
        private readonly ICaravanRepository $caravans,
        private readonly ICaravanLineageRepository $lineage
    ) {
    }

    /**
     * Why the movement cannot be done, or null: it leaves an animal without tag away from its mother.
     *
     * @param array<int, string> $placeByCaravanId where each moving animal ends (MotherCalfSeparation::batch())
     */
    public function refusal(array $placeByCaravanId): ?string
    {
        $alone = $this->caravans->untaggedLabels(array_keys($placeByCaravanId));

        foreach ($alone === [] ? [] : $this->lineage->nursingPairsOf(array_keys($alone)) as $pair) {
            $motherPlace = $placeByCaravanId[$pair['mother_id']] ?? MotherCalfSeparation::batch($pair['mother_batch_id']);

            if (isset($alone[$pair['calf_id']]) && $placeByCaravanId[$pair['calf_id']] === $motherPlace) {
                unset($alone[$pair['calf_id']]);
            }
        }

        return $alone === []
            ? null
            : 'Sin caravana: ' . implode(', ', $alone) . '. Van junto con su madre, o caravanealas antes de separarlas.';
    }

    /**
     * The untagged calves at foot that stand with these mothers: a sheet filled by tag cannot name them.
     *
     * @param list<int> $motherIds
     * @return array<int, int> calf id => mother id
     */
    public function followers(array $motherIds): array
    {
        $followers = [];

        foreach ($this->lineage->nursingPairsOf($motherIds) as $pair) {
            if ($pair['calf_identification'] === null
                && $pair['calf_batch_id'] === $pair['mother_batch_id']
                && in_array($pair['mother_id'], $motherIds, true)) {
                $followers[$pair['calf_id']] = $pair['mother_id'];
            }
        }

        return $followers;
    }
}
