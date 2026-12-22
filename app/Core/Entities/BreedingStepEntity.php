<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\BreedingStepKind;
use App\Core\Exceptions\BreedingStepException;
use App\Core\ValueObjects\BreedingStepAnimal;

/**
 * The step of pregnant females from Recría to Cría: to another batch, with its registered transfer,
 * or the whole batch, which changes activity without moving anybody. In that case it also says
 * which activity the batch had before that day.
 */
final class BreedingStepEntity
{
    /**
     * @param list<BreedingStepAnimal> $animals
     * @param int|null $lastMovementId last movement on record when it was made: it orders the same day
     */
    public function __construct(
        private readonly ?int $id,
        private readonly int $companyId,
        private readonly BreedingStepKind $kind,
        private readonly int $sourceBatchId,
        private readonly int $targetBatchId,
        private readonly string $steppedOn,
        private readonly int $fromActivityId,
        private readonly int $toActivityId,
        private readonly array $animals,
        private readonly ?int $fromBatchTypeId = null,
        private readonly ?int $lastMovementId = null,
        private readonly ?int $serviceOrderId = null,
        private readonly ?int $transferOrderId = null,
        private readonly ?int $recordedByUserId = null,
        private ?string $voidedAt = null,
        private ?int $voidedByUserId = null,
        private ?string $voidReason = null,
    ) {
        if ($animals === []) {
            throw new BreedingStepException('El paso a Cría necesita al menos un animal.');
        }
        if ($kind->movesAnimals() === ($sourceBatchId === $targetBatchId)) {
            throw new BreedingStepException($kind->movesAnimals()
                ? 'El lote de Cría tiene que ser otro que el de origen.'
                : 'Cuando pasa todo el lote, los animales no cambian de lote.');
        }
    }

    public function void(string $reason, ?int $userId, string $at): void
    {
        if ($this->isVoided()) {
            throw new BreedingStepException('Este paso a Cría ya se deshizo.');
        }
        if (trim($reason) === '') {
            throw new BreedingStepException('Indicá el motivo para deshacer el paso a Cría.');
        }

        $this->voidedAt = $at;
        $this->voidedByUserId = $userId;
        $this->voidReason = trim($reason);
    }

    public function isVoided(): bool
    {
        return $this->voidedAt !== null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCompanyId(): int
    {
        return $this->companyId;
    }

    public function getKind(): BreedingStepKind
    {
        return $this->kind;
    }

    public function getSourceBatchId(): int
    {
        return $this->sourceBatchId;
    }

    public function getTargetBatchId(): int
    {
        return $this->targetBatchId;
    }

    public function getSteppedOn(): string
    {
        return $this->steppedOn;
    }

    public function getFromActivityId(): int
    {
        return $this->fromActivityId;
    }

    public function getToActivityId(): int
    {
        return $this->toActivityId;
    }

    public function getFromBatchTypeId(): ?int
    {
        return $this->fromBatchTypeId;
    }

    public function getLastMovementId(): ?int
    {
        return $this->lastMovementId;
    }

    public function getServiceOrderId(): ?int
    {
        return $this->serviceOrderId;
    }

    public function getTransferOrderId(): ?int
    {
        return $this->transferOrderId;
    }

    public function getRecordedByUserId(): ?int
    {
        return $this->recordedByUserId;
    }

    /** @return list<BreedingStepAnimal> */
    public function getAnimals(): array
    {
        return $this->animals;
    }

    /** @return list<int> */
    public function getCaravanIds(): array
    {
        return array_map(static fn (BreedingStepAnimal $a): int => $a->caravanId, $this->animals);
    }

    public function getVoidedAt(): ?string
    {
        return $this->voidedAt;
    }

    public function getVoidedByUserId(): ?int
    {
        return $this->voidedByUserId;
    }

    public function getVoidReason(): ?string
    {
        return $this->voidReason;
    }
}
