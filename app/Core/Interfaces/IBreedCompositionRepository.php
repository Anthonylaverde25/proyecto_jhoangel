<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Enums\BreedSource;
use App\Core\ValueObjects\BreedComposition;

/**
 * The breed composition of animals and semen sires, and the lineage the recalculation walks.
 *
 * Reading rule (2.1): the stored shares if any; else 100 % of a pure or synthetic breed; else
 * 100 % "sin detalle" for Cruza; else no composition (no breed).
 */
interface IBreedCompositionRepository
{
    /**
     * @param list<int> $caravanIds
     * @return array<int, BreedComposition|null> by caravan id; null for an animal without breed
     */
    public function forCaravans(array $caravanIds): array;

    /**
     * An own bull's semen has the bull's composition; an outside sire's, 100 % its breed.
     *
     * @param list<int> $semenSireIds
     * @return array<int, BreedComposition|null> by semen sire id; null for a sire without breed
     */
    public function forSemenSires(array $semenSireIds): array;

    /** The catalog's generic crossbred breed ("Cruza"). */
    public function crossbredBreedId(): ?int;

    /**
     * Saves the breed, where it comes from and the composition. Writes the shares only when the
     * composition differs from what the breed implies, and deletes them otherwise (I2, I3); a
     * declared animal never keeps shares (I4). A null composition leaves no shares.
     */
    public function save(int $caravanId, ?int $breedId, BreedSource $source, ?BreedComposition $composition): void;

    /**
     * @param list<int> $caravanIds
     * @return array<int, array{breed_id: int|null, source: BreedSource, born_here: bool, birth_date: string|null, company_id: int}>
     */
    public function breedStates(array $caravanIds): array;

    /**
     * The calves (born here) of these animals, as mother or as sire.
     *
     * @param list<int> $parentIds
     * @return list<int>
     */
    public function childrenOf(array $parentIds): array;

    /**
     * The confirmed sire of each calf, bull or outside semen, from its lineage.
     *
     * @param list<int> $calfIds
     * @return array<int, array{caravan: int|null, semen: int|null}> only calves with a lineage
     */
    public function siresOf(array $calfIds): array;

    /**
     * The calves whose confirmed sire is this semen sire.
     *
     * @return list<int>
     */
    public function childrenOfSemenSire(int $semenSireId): array;
}
