<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\ShrunkCondition;
use App\Core\Enums\TransferOrderKind;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Enums\WeighingOrderMode;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\ValueObjects\BatchWeighingMeasure;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * A weighing order: which animals go over the scale, why, and on which gut-fill basis.
 *
 * A GROUP order weighs one batch, or every batch of a paddock in one pass, from its loads or from
 * the average of each category. The measure is the document, and the weight each caravan receives
 * is the consequence.
 */
final class WeighingOrderEntity
{
    /**
     * @param WeighingOrderAnimalEntity[] $animals
     * @param WeighingOrderHistoryEntity[] $history
     */
    public function __construct(
        private ?int $id,
        private readonly int $companyId,
        private readonly string $code,
        private TransferOrderStatus $status,
        private readonly TransferOrderKind $kind,
        private readonly WeighingOrderMode $mode,
        private readonly WeighingTypeCode $type,
        private readonly ?int $batchId,
        private readonly ShrunkCondition $shrunkCondition,
        private readonly ?float $shrinkPct,
        private readonly string $weighingDate,
        private readonly ?string $weighingTime,
        private readonly int $plannedHeadCount,
        private readonly ?int $requestedByUserId,
        private ?DateTimeInterface $emittedAt = null,
        private ?DateTimeInterface $firstExecutedAt = null,
        private ?DateTimeInterface $closedAt = null,
        private ?string $responsable = null,
        private readonly ?string $observations = null,
        private ?BatchWeighingMeasure $measure = null,
        private array $animals = [],
        private readonly ?string $batchName = null,
        private readonly ?DateTimeInterface $createdAt = null,
        private ?int $employeeId = null,
        private ?int $completedByEmployeeId = null,
        private ?int $notifiedEmployeeId = null,
        private ?DateTimeInterface $notifiedAt = null,
        private readonly ?string $assigneeName = null,
        private readonly ?string $completedByEmployeeName = null,
        private readonly ?string $notifiedEmployeeName = null,
        private readonly array $history = [],
        private readonly ?int $paddockId = null,
        private readonly ?string $paddockName = null,
    ) {
    }

    /**
     * A batch weighing that already happened, registered in one go: the order is born executed.
     *
     * @param WeighingOrderAnimalEntity[] $animals the animals the weighing covers
     *
     * @throws WeighingOrderDomainException
     */
    public static function registerBatchWeighing(
        int $companyId,
        string $code,
        WeighingTypeCode $type,
        int $batchId,
        ShrunkCondition $shrunkCondition,
        ?float $shrinkPct,
        string $weighingDate,
        ?string $weighingTime,
        ?int $requestedByUserId,
        ?string $responsable,
        ?string $observations,
        BatchWeighingMeasure $measure,
        array $animals,
        ?int $employeeId = null,
        ?int $completedByEmployeeId = null,
    ): self {
        return self::registered(
            $companyId, $code, $type, $batchId, null, $shrunkCondition, $shrinkPct, $weighingDate, $weighingTime,
            $requestedByUserId, $responsable, $observations, $measure, $animals, $employeeId, $completedByEmployeeId
        );
    }

    /**
     * Every batch of a paddock weighed in one pass through the chute, registered in one go. The
     * paddock names the pass; each average and each animal still belongs to its batch.
     *
     * @param WeighingOrderAnimalEntity[] $animals the animals the weighing covers, with their batch
     *
     * @throws WeighingOrderDomainException
     */
    public static function registerPaddockWeighing(
        int $companyId,
        string $code,
        WeighingTypeCode $type,
        int $paddockId,
        ShrunkCondition $shrunkCondition,
        ?float $shrinkPct,
        string $weighingDate,
        ?string $weighingTime,
        ?int $requestedByUserId,
        ?string $responsable,
        ?string $observations,
        BatchWeighingMeasure $measure,
        array $animals,
        ?int $employeeId = null,
        ?int $completedByEmployeeId = null,
    ): self {
        return self::registered(
            $companyId, $code, $type, null, $paddockId, $shrunkCondition, $shrinkPct, $weighingDate, $weighingTime,
            $requestedByUserId, $responsable, $observations, $measure, $animals, $employeeId, $completedByEmployeeId
        );
    }

    /**
     * @param WeighingOrderAnimalEntity[] $animals
     *
     * @throws WeighingOrderDomainException
     */
    private static function registered(
        int $companyId,
        string $code,
        WeighingTypeCode $type,
        ?int $batchId,
        ?int $paddockId,
        ShrunkCondition $shrunkCondition,
        ?float $shrinkPct,
        string $weighingDate,
        ?string $weighingTime,
        ?int $requestedByUserId,
        ?string $responsable,
        ?string $observations,
        BatchWeighingMeasure $measure,
        array $animals,
        ?int $employeeId,
        ?int $completedByEmployeeId,
    ): self {
        if (!$type->allowsGroupWeighing()) {
            throw WeighingOrderDomainException::domainError(
                "\"{$type->label()}\" se pesa animal por animal, no por lote.",
                'TYPE_NOT_FOR_GROUP'
            );
        }

        if ($type->batchEntry() !== $measure->entry) {
            throw WeighingOrderDomainException::domainError(
                "\"{$type->label()}\" no se carga de esa forma.",
                'TYPE_ENTRY_MISMATCH'
            );
        }

        if ($animals === []) {
            throw WeighingOrderDomainException::domainError('El lote no tiene animales para pesar.', 'EMPTY_BATCH');
        }

        $now = new DateTimeImmutable();

        return new self(
            id: null,
            companyId: $companyId,
            code: $code,
            status: TransferOrderStatus::EXECUTED,
            kind: TransferOrderKind::REGISTERED,
            mode: WeighingOrderMode::GROUP,
            type: $type,
            batchId: $batchId,
            shrunkCondition: $shrunkCondition,
            shrinkPct: $shrinkPct,
            weighingDate: $weighingDate,
            weighingTime: $weighingTime,
            plannedHeadCount: count($animals),
            requestedByUserId: $requestedByUserId,
            emittedAt: $now,
            firstExecutedAt: $now,
            closedAt: $now,
            responsable: $responsable,
            observations: $observations,
            measure: $measure,
            animals: $animals,
            employeeId: $employeeId,
            completedByEmployeeId: $completedByEmployeeId,
            paddockId: $paddockId,
        );
    }

    /**
     * What one batch sees of a paddock weighing: its own averages, cages and animals. A batch
     * weighing is already all about its batch.
     */
    public function forBatch(int $batchId): self
    {
        if ($this->paddockId === null || $this->measure === null) {
            return $this;
        }

        $copy = clone $this;
        $copy->measure = $this->measure->forBatch($batchId);
        $copy->animals = array_values(array_filter(
            $this->animals,
            static fn (WeighingOrderAnimalEntity $a): bool => $a->getSourceBatchId() === $batchId
        ));

        return $copy;
    }

    /**
     * Assigns, reassigns, or clears (`null`) the responsible employee on an active (draft or open) order.
     *
     * @throws WeighingOrderDomainException
     */
    public function assign(?int $employeeId, ?string $employeeName = null): void
    {
        if (!$this->status->isActive()) {
            throw WeighingOrderDomainException::domainError(
                "La orden {$this->code} está {$this->status->label()}: no se puede cambiar el responsable.",
                'NOT_ASSIGNABLE'
            );
        }

        $this->employeeId = $employeeId;
        $this->responsable = $employeeId !== null ? $employeeName : null;
    }

    /** Records which staff member completed the order in the field (handover support). */
    public function recordCompletedBy(?int $employeeId): void
    {
        $this->completedByEmployeeId = $employeeId;
    }

    /**
     * Records that this firm, still-open weighing order was communicated via WhatsApp.
     *
     * @throws WeighingOrderDomainException
     */
    public function recordWhatsAppNotification(int $employeeId, ?DateTimeInterface $at = null): void
    {
        if (!$this->canShareWhatsApp()) {
            throw WeighingOrderDomainException::domainError(
                "La orden {$this->code} está {$this->status->label()}: sólo se comunican órdenes emitidas abiertas.",
                'ORDER_NOT_COMMUNICABLE'
            );
        }

        $this->notifiedEmployeeId = $employeeId;
        $this->notifiedAt = $at ?? new DateTimeImmutable();
    }

    /** Only firm, still-open orders (ISSUED or PARTIAL) can be communicated via WhatsApp; never drafts, closed, or cancelled. */
    public function canShareWhatsApp(): bool
    {
        return $this->status->isOpen();
    }

    public function assignId(int $id): void
    {
        $this->id = $id;
    }

    public function animalByCaravanId(int $caravanId): ?WeighingOrderAnimalEntity
    {
        foreach ($this->animals as $animal) {
            if ($animal->getCaravanId() === $caravanId) {
                return $animal;
            }
        }

        return null;
    }

    public function totalHeads(): int
    {
        return $this->measure?->headCount ?? 0;
    }

    public function totalNetWeight(): float
    {
        return $this->measure?->netWeight ?? 0.0;
    }

    /** Null over several categories or batches: one figure over cows and calves describes no animal. */
    public function averageWeight(): ?float
    {
        if ($this->measure === null || $this->measure->headCount === 0 || count($this->measure->averagesByCategory()) > 1) {
            return null;
        }

        return $this->measure->averageWeight();
    }

    public function weighedCount(): int
    {
        return count(array_filter(
            $this->animals,
            static fn (WeighingOrderAnimalEntity $a): bool => $a->getStatus() === WeighingOrderAnimalEntity::STATUS_WEIGHED
        ));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCompanyId(): int
    {
        return $this->companyId;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getStatus(): TransferOrderStatus
    {
        return $this->status;
    }

    public function getKind(): TransferOrderKind
    {
        return $this->kind;
    }

    public function getMode(): WeighingOrderMode
    {
        return $this->mode;
    }

    public function getType(): WeighingTypeCode
    {
        return $this->type;
    }

    public function getBatchId(): ?int
    {
        return $this->batchId;
    }

    public function getBatchName(): ?string
    {
        return $this->batchName;
    }

    public function getPaddockId(): ?int
    {
        return $this->paddockId;
    }

    public function getPaddockName(): ?string
    {
        return $this->paddockName;
    }

    public function getShrunkCondition(): ShrunkCondition
    {
        return $this->shrunkCondition;
    }

    public function getShrinkPct(): ?float
    {
        return $this->shrinkPct;
    }

    public function getWeighingDate(): string
    {
        return $this->weighingDate;
    }

    public function getWeighingTime(): ?string
    {
        return $this->weighingTime;
    }

    public function getPlannedHeadCount(): int
    {
        return $this->plannedHeadCount;
    }

    public function getRequestedByUserId(): ?int
    {
        return $this->requestedByUserId;
    }

    public function getEmittedAt(): ?DateTimeInterface
    {
        return $this->emittedAt;
    }

    public function getFirstExecutedAt(): ?DateTimeInterface
    {
        return $this->firstExecutedAt;
    }

    public function getClosedAt(): ?DateTimeInterface
    {
        return $this->closedAt;
    }

    public function getResponsable(): ?string
    {
        return $this->responsable;
    }

    public function getObservations(): ?string
    {
        return $this->observations;
    }

    public function getCreatedAt(): ?DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getMeasure(): ?BatchWeighingMeasure
    {
        return $this->measure;
    }

    /** @return WeighingOrderAnimalEntity[] */
    public function getAnimals(): array
    {
        return $this->animals;
    }

    public function getEmployeeId(): ?int
    {
        return $this->employeeId;
    }

    public function getCompletedByEmployeeId(): ?int
    {
        return $this->completedByEmployeeId;
    }

    public function getNotifiedEmployeeId(): ?int
    {
        return $this->notifiedEmployeeId;
    }

    public function getNotifiedAt(): ?DateTimeInterface
    {
        return $this->notifiedAt;
    }

    public function getAssigneeName(): ?string
    {
        return $this->assigneeName;
    }

    public function getCompletedByEmployeeName(): ?string
    {
        return $this->completedByEmployeeName;
    }

    public function getNotifiedEmployeeName(): ?string
    {
        return $this->notifiedEmployeeName;
    }

    /** @return WeighingOrderHistoryEntity[] */
    public function getHistory(): array
    {
        return $this->history;
    }
}
