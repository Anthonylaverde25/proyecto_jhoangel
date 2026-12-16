<?php

declare(strict_types=1);

namespace App\Core\Entities;

final class BatchEntity
{
    public function __construct(
        private readonly ?int $id,
        private string $name,
        private ?int $farmId,
        private ?string $observaciones,
        private bool $isActive = true,
        private ?\DateTimeInterface $createdAt = null,
        private ?string $farmName = null,
        private ?int $providerId = null,
        private ?string $providerName = null,
        private ?int $activityId = null,
        private ?string $activityName = null,
        private ?string $activityCode = null,
        private ?float $currentWeight = null,
        private ?float $totalWeight = null,
        private ?int $weighedCount = null,
        private ?int $caravansCount = null,
        private ?int $batchTypeId = null,
        private ?string $batchTypeName = null,
        private ?string $batchTypeCode = null,
        private bool $isSystem = false,
        private ?string $renspa = null,
        private bool $knowsToEat = false,
        private ?bool $isConfined = null,
        private ?int $ageInMonths = null,
        private ?float $minWeight = null,
        private ?float $maxWeight = null,
        private bool $wasEmptied = false,
        private ?int $pendingIdentificationCount = null
    ) {
    }

    /** Calves at foot in the batch; null when not read. */
    private ?int $nursingCount = null;

    /** Calves at foot with a current weight. */
    private ?int $nursingWeighedCount = null;

    /** Kilos of the calves at foot with a current weight. */
    private ?float $nursingTotalWeight = null;

    public function setNursingCalves(int $count, int $weighedCount, float $totalWeight): void
    {
        $this->nursingCount = $count;
        $this->nursingWeighedCount = $weighedCount;
        $this->nursingTotalWeight = $totalWeight;
    }

    /** Bulls of a running service inside caravansCount, outside every measure of the batch. */
    private int $bullsOnServiceCount = 0;

    private int $bullsOnServiceWeighedCount = 0;

    private float $bullsOnServiceTotalWeight = 0.0;

    public function setBullsOnService(int $count, int $weighedCount, float $totalWeight): void
    {
        $this->bullsOnServiceCount = $count;
        $this->bullsOnServiceWeighedCount = $weighedCount;
        $this->bullsOnServiceTotalWeight = $totalWeight;
    }

    public function getBullsOnServiceCount(): int
    {
        return $this->bullsOnServiceCount;
    }

    public function getBullsOnServiceWeighedCount(): int
    {
        return $this->bullsOnServiceWeighedCount;
    }

    public function getBullsOnServiceTotalWeight(): float
    {
        return $this->bullsOnServiceTotalWeight;
    }

    /** Calves born here that still wait for their tag; null when not read. */
    private ?int $untaggedCalfCount = null;

    /** How many categories the current weights of the batch span; null when not read. */
    private ?int $weighedCategoryCount = null;

    public function getWeighedCategoryCount(): ?int
    {
        return $this->weighedCategoryCount;
    }

    public function setWeighedCategoryCount(?int $count): void
    {
        $this->weighedCategoryCount = $count;
    }

    public function getUntaggedCalfCount(): ?int
    {
        return $this->untaggedCalfCount;
    }

    public function setUntaggedCalfCount(?int $count): void
    {
        $this->untaggedCalfCount = $count;
    }

    public function getNursingCount(): ?int
    {
        return $this->nursingCount;
    }

    public function getNursingWeighedCount(): ?int
    {
        return $this->nursingWeighedCount;
    }

    public function getNursingTotalWeight(): ?float
    {
        return $this->nursingTotalWeight;
    }

    /**
     * Head of entry orders received by count on this batch whose caravans are still to write: they
     * are in the batch, but no caravan of the batch stands for them yet. Null when not read.
     */
    public function getPendingIdentificationCount(): ?int
    {
        return $this->pendingIdentificationCount;
    }

    public function setPendingIdentificationCount(?int $count): void
    {
        $this->pendingIdentificationCount = $count;
    }

    /**
     * The head the batch holds: its caravans plus the head pending identification. What the stock
     * views count; operations on animals count caravans.
     */
    public function getHeadCount(): ?int
    {
        if ($this->caravansCount === null && $this->pendingIdentificationCount === null) {
            return null;
        }

        return (int) $this->caravansCount + (int) $this->pendingIdentificationCount;
    }

    /**
     * The active service running on the batch, when the repository read it.
     *
     * @var array{id: int, code: string, status: string, planned_start_date: ?string, is_controlled_service: bool, entry_kind: string}|null
     */
    private ?array $activeServiceOrder = null;

    private bool $activeServiceOrderLoaded = false;

    /**
     * @param array{id: int, code: string, status: string, planned_start_date: ?string, is_controlled_service: bool, entry_kind: string}|null $order
     */
    public function setActiveServiceOrder(?array $order): void
    {
        $this->activeServiceOrder = $order;
        $this->activeServiceOrderLoaded = true;
    }

    /**
     * @return array{id: int, code: string, status: string, planned_start_date: ?string, is_controlled_service: bool, entry_kind: string}|null
     */
    public function getActiveServiceOrder(): ?array
    {
        return $this->activeServiceOrder;
    }

    public function isActiveServiceOrderLoaded(): bool
    {
        return $this->activeServiceOrderLoaded;
    }

    /**
     * The paddock the batch is in today, when the repository read it (null = in none).
     *
     * @var array{id: int, name: string, kind: string, since: string}|null
     */
    private ?array $currentPaddock = null;

    private bool $currentPaddockLoaded = false;

    /** @param array{id: int, name: string, kind: string, since: string}|null $paddock */
    public function setCurrentPaddock(?array $paddock): void
    {
        $this->currentPaddock = $paddock;
        $this->currentPaddockLoaded = true;
    }

    /** @return array{id: int, name: string, kind: string, since: string}|null */
    public function getCurrentPaddock(): ?array
    {
        return $this->currentPaddock;
    }

    public function isCurrentPaddockLoaded(): bool
    {
        return $this->currentPaddockLoaded;
    }

    /**
     * The order that keeps the batch from starting another, when the repository read it.
     *
     * @var array{id: int, code: string, status: string, entry_kind: string}|null
     */
    private ?array $unclosedServiceOrder = null;

    private bool $unclosedServiceOrderLoaded = false;

    /**
     * @param array{id: int, code: string, status: string, entry_kind: string}|null $order
     */
    public function setUnclosedServiceOrder(?array $order): void
    {
        $this->unclosedServiceOrder = $order;
        $this->unclosedServiceOrderLoaded = true;
    }

    /**
     * @return array{id: int, code: string, status: string, entry_kind: string}|null
     */
    public function getUnclosedServiceOrder(): ?array
    {
        return $this->unclosedServiceOrder;
    }

    public function isUnclosedServiceOrderLoaded(): bool
    {
        return $this->unclosedServiceOrderLoaded;
    }

    public function getCurrentWeight(): ?float
    {
        return $this->currentWeight;
    }

    public function setCurrentWeight(?float $currentWeight): void
    {
        $this->currentWeight = $currentWeight;
    }

    public function getCaravansCount(): ?int
    {
        return $this->caravansCount;
    }

    public function setCaravansCount(?int $caravansCount): void
    {
        $this->caravansCount = $caravansCount;
    }

    /**
     * Measured mass of the batch: additive and conserved when animals are split between
     * batches, which is what makes a transfer readable as a transfer and not as a loss.
     */
    public function getTotalWeight(): ?float
    {
        return $this->totalWeight;
    }

    public function setTotalWeight(?float $totalWeight): void
    {
        $this->totalWeight = $totalWeight;
    }

    /** Head the average was computed over; may be smaller than the batch. */
    public function getWeighedCount(): ?int
    {
        return $this->weighedCount;
    }

    public function setWeighedCount(?int $weighedCount): void
    {
        $this->weighedCount = $weighedCount;
    }

    public function getActivityId(): ?int
    {
        return $this->activityId;
    }

    public function getActivityName(): ?string
    {
        return $this->activityName;
    }

    public function getActivityCode(): ?string
    {
        return $this->activityCode;
    }


    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getFarmId(): ?int
    {
        return $this->farmId;
    }

    public function getObservaciones(): ?string
    {
        return $this->observaciones;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getFarmName(): ?string
    {
        return $this->farmName;
    }

    public function setFarmName(?string $farmName): void
    {
        $this->farmName = $farmName;
    }

    public function getProviderId(): ?int
    {
        return $this->providerId;
    }

    public function setProviderId(?int $providerId): void
    {
        $this->providerId = $providerId;
    }

    public function getProviderName(): ?string
    {
        return $this->providerName;
    }

    public function setProviderName(?string $providerName): void
    {
        $this->providerName = $providerName;
    }

    public function updateDetails(string $name, ?string $observaciones): void
    {
        $this->name = $name;
        $this->observaciones = $observaciones;
    }

    public function activate(): void
    {
        $this->isActive = true;
    }

    public function deactivate(): void
    {
        $this->isActive = false;
    }

    public function setActivityId(int $activityId): void
    {
        $this->activityId = $activityId;
    }

    public function getBatchTypeId(): ?int
    {
        return $this->batchTypeId;
    }

    public function getBatchTypeName(): ?string
    {
        return $this->batchTypeName;
    }

    public function getBatchTypeCode(): ?string
    {
        return $this->batchTypeCode;
    }

    public function setBatchTypeId(?int $batchTypeId): void
    {
        $this->batchTypeId = $batchTypeId;
    }

    public function isSystem(): bool
    {
        return $this->isSystem;
    }

    public function isExternal(): bool
    {
        return $this->providerId !== null;
    }

    public function isOwn(): bool
    {
        return !$this->isExternal();
    }

    public function isCria(): bool
    {
        return strtoupper((string) $this->activityCode) === 'CRIA';
    }

    /**
     * A batch the user may choose for a reproductive service: own, of Cría or of Recría (heifers are
     * served where they are raised). Any other own batch can only be left with the bulls unplanned.
     */
    public function canBeChosenForService(): bool
    {
        return $this->isOwn() && in_array(strtoupper((string) $this->activityCode), ['CRIA', 'RECRIA'], true);
    }

    /** Females that could start a service today: not pregnant and of a reproductive category. */
    private int $serviceableFemalesCount = 0;

    public function setServiceableFemalesCount(int $count): void
    {
        $this->serviceableFemalesCount = $count;
    }

    public function getServiceableFemalesCount(): int
    {
        return $this->serviceableFemalesCount;
    }

    private int $serviceFemalesCount = 0;
    private int $unplannedFemalesCount = 0;

    /** Females exposed today: chosen for the running service, and with bulls without planning it. */
    public function setFemalesInService(int $chosen, int $unplanned): void
    {
        $this->serviceFemalesCount = $chosen;
        $this->unplannedFemalesCount = $unplanned;
    }

    public function getServiceFemalesCount(): int
    {
        return $this->serviceFemalesCount;
    }

    public function getUnplannedFemalesCount(): int
    {
        return $this->unplannedFemalesCount;
    }

    public function getRenspa(): ?string
    {
        return $this->renspa;
    }

    public function setRenspa(?string $renspa): void
    {
        $this->renspa = $renspa;
    }

    public function knowsToEat(): bool
    {
        return $this->knowsToEat;
    }

    public function setKnowsToEat(bool $knowsToEat): void
    {
        $this->knowsToEat = $knowsToEat;
    }

    /**
     * Management system of this batch instance: true = confined (pen, trough feeding),
     * false = extensive (pasture), null = nobody declared it yet. Orthogonal to the
     * batch type, asked for in every productive activity, and mutable.
     *
     * The null is not an oversight: collapsing it into false would make the system
     * assert a fact only the producer knows.
     */
    public function isConfined(): ?bool
    {
        return $this->isConfined;
    }

    public function setIsConfined(?bool $isConfined): void
    {
        $this->isConfined = $isConfined;
    }

    /**
     * Whether the management system is a fact somebody stated, as opposed to a
     * question nobody has been asked.
     */
    public function declaresManagementSystem(): bool
    {
        return $this->isConfined !== null;
    }

    public function getAgeInMonths(): ?int
    {
        return $this->ageInMonths;
    }

    public function setAgeInMonths(?int $ageInMonths): void
    {
        $this->ageInMonths = $ageInMonths;
    }

    public function getMinWeight(): ?float
    {
        return $this->minWeight;
    }

    public function setMinWeight(?float $minWeight): void
    {
        $this->minWeight = $minWeight;
    }

    public function getMaxWeight(): ?float
    {
        return $this->maxWeight;
    }

    public function setMaxWeight(?float $maxWeight): void
    {
        $this->maxWeight = $maxWeight;
    }

    /**
     * True when at least one animal left this batch: the batch is reusable and keeps
     * its activity, type and management system, but it is empty because it was
     * emptied, not because it never held animals.
     */
    public function wasEmptied(): bool
    {
        return $this->wasEmptied;
    }

    public function setWasEmptied(bool $wasEmptied): void
    {
        $this->wasEmptied = $wasEmptied;
    }

    public function isWeaningBatch(): bool
    {
        return $this->batchTypeCode === 'WEANING';
    }
}

