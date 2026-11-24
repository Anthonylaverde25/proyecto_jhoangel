<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\EntryOrderDeviationKind;
use App\Core\Exceptions\EntryOrderDomainException;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Something an entry order did differently from its plan: caravans that entered another batch
 * than the distribution in force said, or the distribution changed after the purchase. Internal —
 * not settled with the seller like an incident —, never blocking: recorded after the fact, then
 * reviewed by whoever planned (somebody says they saw it, and why it is fine).
 */
final class EntryOrderDeviationEntity
{
    private bool $reviewedNow = false;

    /**
     * @param array<string, mixed> $metadata caravans, rules before and after
     */
    public function __construct(
        private readonly ?int $id,
        private readonly EntryOrderDeviationKind $kind,
        private readonly ?string $planned,
        private readonly ?string $actual,
        private readonly ?int $plannedBatchId,
        private readonly ?int $actualBatchId,
        private readonly int $headCount,
        private readonly array $metadata,
        private readonly ?string $reason,
        private readonly ?int $dteId = null,
        private readonly ?string $dteNumber = null,
        private readonly ?int $recordedByUserId = null,
        private readonly ?DateTimeInterface $createdAt = null,
        private ?DateTimeInterface $reviewedAt = null,
        private ?int $reviewedByUserId = null,
        private ?string $reviewNote = null,
        private readonly ?string $recordedByUserName = null,
        private readonly ?string $reviewedByUserName = null
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function record(
        EntryOrderDeviationKind $kind,
        ?string $planned,
        ?string $actual,
        ?int $plannedBatchId,
        ?int $actualBatchId,
        int $headCount,
        array $metadata,
        ?string $reason,
        ?string $dteNumber,
        ?int $userId
    ): self {
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        return new self(
            id: null,
            kind: $kind,
            planned: $planned,
            actual: $actual,
            plannedBatchId: $plannedBatchId,
            actualBatchId: $actualBatchId,
            headCount: $headCount,
            metadata: $metadata,
            reason: $reason,
            dteNumber: $dteNumber,
            recordedByUserId: $userId
        );
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function review(?string $note, ?int $userId): void
    {
        if ($this->reviewedAt !== null) {
            throw EntryOrderDomainException::invalid('El desvío ya está revisado.', 'DEVIATION_ALREADY_REVIEWED');
        }

        $this->reviewNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        $this->reviewedByUserId = $userId;
        $this->reviewedAt = new DateTimeImmutable();
        $this->reviewedNow = true;
    }

    public function isOpen(): bool
    {
        return $this->reviewedAt === null;
    }

    public function isReviewedNow(): bool
    {
        return $this->reviewedNow;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): EntryOrderDeviationKind
    {
        return $this->kind;
    }

    public function getPlanned(): ?string
    {
        return $this->planned;
    }

    public function getActual(): ?string
    {
        return $this->actual;
    }

    public function getPlannedBatchId(): ?int
    {
        return $this->plannedBatchId;
    }

    public function getActualBatchId(): ?int
    {
        return $this->actualBatchId;
    }

    public function getHeadCount(): int
    {
        return $this->headCount;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getDteId(): ?int
    {
        return $this->dteId;
    }

    public function getDteNumber(): ?string
    {
        return $this->dteNumber;
    }

    public function getRecordedByUserId(): ?int
    {
        return $this->recordedByUserId;
    }

    public function getCreatedAt(): ?DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getReviewedAt(): ?DateTimeInterface
    {
        return $this->reviewedAt;
    }

    public function getReviewedByUserId(): ?int
    {
        return $this->reviewedByUserId;
    }

    public function getReviewNote(): ?string
    {
        return $this->reviewNote;
    }

    public function getRecordedByUserName(): ?string
    {
        return $this->recordedByUserName;
    }

    public function getReviewedByUserName(): ?string
    {
        return $this->reviewedByUserName;
    }
}
