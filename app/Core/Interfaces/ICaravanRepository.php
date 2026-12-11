<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\CaravanEntity;
use App\Core\ValueObjects\CaravanNumber;

interface ICaravanRepository
{
    /**
     * @param CaravanEntity $caravan
     * @return CaravanEntity
     */
    public function save(CaravanEntity $caravan): CaravanEntity;

    public function findByIdentification(CaravanNumber $identification): ?CaravanEntity;

    /**
     * Resolves many caravans by identification in a single query.
     *
     * A scanned sheet carries a whole troop, so looking them up one by one turns a
     * page of 200 head into 200 round trips. The keys of the returned map are the
     * identifications upper-cased and trimmed, so the caller can look up a raw OCR
     * reading without normalising twice.
     *
     * @param string[] $identifications
     * @return array<string, CaravanEntity>
     */
    public function findByIdentifications(array $identifications): array;

    /**
     * @param CaravanNumber $identification
     * @return CaravanEntity|null
     */
    public function findByIdentificationGlobal(CaravanNumber $identification): ?CaravanEntity;

    /**
     * Resolves who holds each of the given tags across every company of the tenant, in a
     * single query. Tags that nobody holds are simply absent from the returned map.
     *
     * @param string[] $identifications
     * @return array<string, \App\Core\ValueObjects\CaravanOwnership> keyed by identification
     */
    public function findOwnershipByIdentifications(array $identifications): array;

    /**
     * @param int $id
     * @return CaravanEntity|null
     */
    public function findById(int $id): ?CaravanEntity;

    /**
     * Ids, among the given ones, of caravans sitting in a batch whose farm belongs to a provider.
     *
     * @param int[] $caravanIds
     * @return int[]
     */
    public function findIdsInExternalBatches(array $caravanIds): array;

    /**
     * @param string|null $scope 'own' | 'external' | 'all'
     * @return CaravanEntity[]
     */
    public function findAll(?string $scope = 'own'): array;

    /**
     * A page of the light caravan list (inventory tables), with the same meaning of "own" as findAll.
     *
     * @return \App\Core\ValueObjects\PaginatedResult<\App\Core\ValueObjects\CaravanSummaryRow>
     */
    public function paginateSummary(\App\Core\ValueObjects\CaravanSummaryCriteria $criteria): \App\Core\ValueObjects\PaginatedResult;

    /**
     * Head count of the active company's own herd, with the same meaning of "own" as findAll:
     * animals in third-party farms (still the provider's) are left out.
     */
    public function countOwn(): int;

    /**
     * Demographic composition of the own herd broken down by sex and category.
     *
     * @return array{
     *     total: int,
     *     by_sex: array{
     *         females: array{count: int, percentage: float, categories: array<int, array<string, mixed>>},
     *         males: array{count: int, percentage: float, categories: array<int, array<string, mixed>>}
     *     }
     * }
     */
    public function getDemographicsBreakdown(): array;


    /**
     * The category and sex of each animal in possession in a batch that is there: a bull out on a
     * service stays in its batch but is not grazing with it, so it is left out.
     *
     * @return array<int, array{categoryId: ?int, sex: string}> by caravan id
     */
    public function findResidentAnimalsByBatch(int $batchId): array;

    /**
     * @param int $batchId
     * @return int
     */
    public function countByBatch(int $batchId): int;

    /** The herd of the batch: every caravan it holds except the bulls of a running service. */
    public function countResidentByBatch(int $batchId): int;

    /**
     * The calves of the list that still wait for their tag, named after their mother.
     *
     * @param int[] $caravanIds
     * @return array<int, string> caravan id => label ("Cría de 4521 ♀")
     */
    public function untaggedLabels(array $caravanIds): array;

    /**
     * The calves of a batch that still wait for their tag, oldest first.
     *
     * @return list<array{id: int, label: string, sex: string, birth_date: string, birth_weight: ?float, mother_id: int, mother_identification: string}>
     */
    public function findUntaggedCalvesByBatch(int $batchId): array;

    /**
     * @param int $batchId
     * @return float|null
     */
    public function getAverageWeightByBatch(int $batchId): ?float;

    /**
     * @param int $batchId
     * @return float|null
     */
    public function getMinWeightByBatch(int $batchId): ?float;

    /**
     * @param int $batchId
     * @return float|null
     */
    public function getMaxWeightByBatch(int $batchId): ?float;

    /**
     * @param int $id
     * @return bool
     */
    public function delete(int $id): bool;

    /**
     * @return \App\Core\Entities\BirthHistoryEntity[]
     */
    public function findBirthHistory(): array;

    /**
     * Update the batch assignment and optionally the category/subcategory IDs of a caravan.
     */
    public function updateBatchAndCategory(int $caravanId, int $batchId, ?int $categoryId = null, ?int $subcategoryId = null): void;

    /**
     * Moves the animal and reclassifies it. The old subcategory belongs to the old category, so
     * it is replaced by the one given, or cleared rather than left pointing at a category the
     * animal no longer has.
     */
    public function updateBatchAndReclassify(int $caravanId, int $batchId, int $categoryId, ?int $subcategoryId = null): void;

    /**
     * Narrow write of the category pair. Like `updateTeeth()`, deliberately not a full `save()`:
     * it is used inside flows that already wrote other columns of the same caravan.
     */
    public function updateCategory(int $caravanId, int $categoryId, ?int $subcategoryId): void;

    /**
     * Narrow write of the dentition read at the chute.
     *
     * Deliberately not a full `save()`: that rewrites the reproductive detail and every
     * gestation of the animal from the entity in hand, which is far more than a sheet
     * that measured a mouth is entitled to touch.
     */
    public function updateTeeth(int $caravanId, int $teeth): void;

    /**
     * Moves caravans into a batch and returns EVERY batch whose membership changed,
     * the source ones included.
     *
     * This is the only supported way to change the batch of an animal. The aggregate
     * weight of a batch is a derived value of its current membership, so returning the
     * affected batches is what keeps a caller from silently leaving one of them stale.
     *
     * @param  int[] $caravanIds
     * @return int[] ids of the affected batches (sources and target)
     */
    public function moveCaravansToBatch(
        array $caravanIds,
        int $targetBatchId,
        ?int $categoryId = null,
        ?int $subcategoryId = null
    ): array;

    /**
     * How many head of the herd have a current weight. This is the set the average is computed
     * over, and it may be smaller than the batch itself. Bulls on service are never part of it:
     * this method and the other weight aggregates below measure the herd.
     */
    public function countWeighedByBatch(int $batchId): int;

    /**
     * Measured mass of the batch: the sum over the animals with a current weight.
     * Unlike the average, this is additive and conserved when a batch is split.
     */
    public function getTotalWeightByBatch(int $batchId): ?float;

    /** Newest individual weighing date behind the current aggregate of the batch. */
    public function getLatestWeighingDateByBatch(int $batchId): ?\DateTimeInterface;

    /**
     * @param int $batchId
     * @return CaravanEntity[]
     */
    public function findGestatingByBatch(int $batchId): array;

    /**
     * Every female of the company in possession with a current gestation, as the candidates a
     * dictated tag is matched against (AI births).
     *
     * @return list<array{identification: string, caravan_id: int, batch_name: ?string, due_date: ?string, category_code: ?string, category_name: ?string}>
     */
    public function findGestatingTagCandidates(int $companyId): array;

    /**
     * IDs of the females physically in a batch right now that can be serviced: those
     * already carrying an active gestation, and those of a category that does not breed (a
     * calf at foot), are left out. With $onlyBreedingEligible the
     * females the owner excluded from breeding are left out too (controlled service / AI);
     * natural service exposes them anyway, since they share the paddock with the bulls.
     *
     * @return int[]
     */
    public function findServiceableFemaleIdsInBatch(int $batchId, bool $onlyBreedingEligible = false): array;

    /**
     * Empty females in the batch that the owner excluded from breeding.
     *
     * @return int[]
     */
    public function findBreedingExcludedFemaleIdsInBatch(int $batchId): array;

    /**
     * Males of the company in a breeding category (torito, toro): the bulls a service could take,
     * before the owner's decision and the veterinary verdict are applied.
     *
     * @return array<int, string> caravan id => identification
     */
    public function findBreedingMales(int $companyId): array;

    /**
     * The owner's breeding decision for one animal; null when the caravan does not exist.
     */
    public function findBreedingEligibility(int $caravanId): ?\App\Core\ValueObjects\BreedingEligibility;

    /**
     * The category of one animal as breeding sees it: its name and whether the catalog says it
     * breeds. Null when the caravan does not exist or has no category.
     *
     * @return array{name: string, is_reproductive: bool}|null
     */
    public function findCategoryBreedingProfile(int $caravanId): ?array;

    /**
     * The animals of the company's own active batches of these types, the bulls of a running
     * service excluded (they are passing through): what is checked against each batch type.
     *
     * @param list<int> $batchTypeIds
     * @return list<CaravanEntity>
     */
    public function findResidentsInBatchTypes(int $companyId, array $batchTypeIds): array;
}
