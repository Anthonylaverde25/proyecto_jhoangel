<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * One line of the light caravan list: what an inventory table shows, without the lineage and
 * gestation trees of the full entity.
 *
 * `gestationStatus` is a GestationStatus: PREGNANT with a current gestation, EMPTY by her last
 * tacto, UNDIAGNOSED otherwise; null for a male or for a category that does not breed (a calf).
 *
 * `isReproductiveCategory` is the catalog's word on the category; null when it has none.
 */
final readonly class CaravanSummaryRow
{
    public function __construct(
        public int $id,
        /** Null while a calf born here waits for its tag. */
        public ?string $identification,
        public ?int $categoryId,
        public ?string $categoryName,
        public ?int $subcategoryId,
        public ?string $subcategoryName,
        public ?int $teeth,
        public ?float $entryWeight,
        public ?float $currentWeight,
        public ?int $breedId,
        public ?string $breedName,
        public string $sex,
        public ?string $entryDate,
        public ?int $batchId,
        public ?string $batchName,
        public ?string $farmName,
        public ?\DateTimeImmutable $batchAssignedAt,
        public ?string $gestationStatus,
        public bool $isBreedingEligible = true,
        public ?string $breedingExclusionReason = null,
        public ?bool $isReproductiveCategory = null,
        /** The tag, or "Cría de 4521 ♀" while it has none. */
        public string $label = '',
        /** The day it died and the cause, for an animal registered dead. */
        public ?string $deathDate = null,
        public ?string $deathCause = null,
        /** The day it left by an exit order and that order's code (the "Vendida" mark). */
        public ?string $exitDate = null,
        public ?string $exitOrderCode = null,
        public ?string $castrationStatus = null,
        public ?string $castrationStatusLabel = null,
        public ?array $castration = null,
        /** The running service that keeps this bull in the batch for now; null for everyone else. */
        public ?string $serviceOrderCodeOnStay = null,
        public ?string $dehorningStatus = null,
        public ?string $dehorningStatusLabel = null,
        public ?array $dehorning = null,
        /** A cow of her first calving, as far as the records here tell (see PrimiparitySubquery). */
        public bool $isPrimiparous = false,
        /**
         * A female without a pregnancy that lost her calf and was not served since: the state the
         * full entity derives ({code, label, milk_until}); null for everyone else.
         *
         * @var array{code: string, label: string, milk_until: ?string}|null
         */
        public ?array $calfLoss = null,
        /**
         * The tacto that found her empty, when the status is EMPTY.
         *
         * @var array{date: string, order_id: int, order_code: string}|null
         */
        public ?array $emptyTacto = null,
    ) {
    }
}
