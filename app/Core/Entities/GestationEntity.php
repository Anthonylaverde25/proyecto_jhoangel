<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\GestationStage;
use App\Core\Services\DiagnosedConceptionCheck;
use App\Core\ValueObjects\SireEntry;

class GestationEntity
{
    /** A bovine gestation lasts about 283 days (nine months and ten days), not nine months. */
    public const GESTATION_DAYS = 283;

    /**
     * @param SireEntry[] $sires
     */
    public function __construct(
        private ?int $id,
        private ?string $startDate,
        private ?string $estimatedDueDate,
        private bool $isCurrent,
        private ?bool $success,
        private ?int $lossReasonId,
        private ?string $lossNotes,
        private ?string $endDate,
        private ?string $notes,
        /** Declared at the diagnosis, or derived from the months; null when only "pregnant" was declared. */
        private ?GestationStage $gestationStage,
        /** Declared at the diagnosis (scan); null when not declared. Never defaulted. */
        private ?float $gestationMonths,
        private array $sires = [],
        private ?int $serviceOrderId = null,
        /** The day an N reported she passed her due date without calving. The alert is open while the gestation is current. */
        private ?string $calvingOverdueReportedAt = null,
        /** The code of the loss reason it was closed with (STILLBORN, ABORTION…), when known. Read-only. */
        private readonly ?string $lossReasonCode = null,
        /** Months of pregnancy when it was lost: deduced from its due date, or declared. */
        private ?float $lossGestationMonths = null,
        /** A full-term calving whose calf was born alive and died at foot (M): closed successful. */
        private bool $calfDiedAtFoot = false
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getServiceOrderId(): ?int
    {
        return $this->serviceOrderId;
    }

    public function getStartDate(): ?string
    {
        return $this->startDate;
    }

    public function getEstimatedDueDate(): ?string
    {
        // Estimated from the declared months, or from the stage's reference months: a planning
        // figure, never stored as a declared fact. Nothing to estimate from without either.
        $monthsForEstimate = $this->gestationMonths ?? $this->gestationStage?->toDefaultMonths();
        if ($this->estimatedDueDate === null && $this->startDate !== null && $monthsForEstimate !== null) {
            try {
                $startDateObj = new \DateTime($this->startDate);
                $daysRemaining = (int) round(self::GESTATION_DAYS - $monthsForEstimate * DiagnosedConceptionCheck::DAYS_PER_MONTH);
                if ($daysRemaining < 0) {
                    $daysRemaining = 0;
                }
                $dueDateObj = clone $startDateObj;
                $dueDateObj->modify("+{$daysRemaining} days");
                return $dueDateObj->format('Y-m-d');
            } catch (\Exception $e) {
                return null;
            }
        }
        return $this->estimatedDueDate;
    }

    public function isCurrent(): bool
    {
        return $this->isCurrent;
    }

    public function getSuccess(): ?bool
    {
        return $this->success;
    }

    public function getLossReasonId(): ?int
    {
        return $this->lossReasonId;
    }

    public function getLossReasonCode(): ?string
    {
        return $this->lossReasonCode;
    }

    /**
     * Closed by a calf born dead: a loss charged to the mother's reproductive record.
     */
    public function isStillbirth(): bool
    {
        return $this->success === false && $this->lossReasonCode === 'STILLBORN';
    }

    public function getLossGestationMonths(): ?float
    {
        return $this->lossGestationMonths;
    }

    public function isCalfDiedAtFoot(): bool
    {
        return $this->calfDiedAtFoot;
    }

    /**
     * M: she calved a live calf that died at foot. The gestation stays successful.
     */
    public function markCalfDiedAtFoot(): void
    {
        $this->calfDiedAtFoot = true;
    }

    /**
     * Months of pregnancy on a day, counted back from the due date; null without one.
     */
    public function monthsAt(string $date): ?float
    {
        $due = $this->getEstimatedDueDate();

        if ($due === null) {
            return null;
        }

        try {
            $daysToDue = (int) (new \DateTimeImmutable(substr($date, 0, 10)))->diff(new \DateTimeImmutable($due))->format('%r%a');
        } catch (\Exception) {
            return null;
        }

        $months = (self::GESTATION_DAYS - $daysToDue) / DiagnosedConceptionCheck::DAYS_PER_MONTH;

        return round(max(0.0, min($months, 10.0)), 1);
    }

    public function getCalvingOverdueReportedAt(): ?string
    {
        return $this->calvingOverdueReportedAt;
    }

    /**
     * She passed her due date without calving and has not calved or lost the pregnancy since.
     */
    public function isCalvingOverdue(): bool
    {
        return $this->isCurrent && $this->calvingOverdueReportedAt !== null;
    }

    /**
     * N: the round found her past her due date without calving. Only on a current gestation, and
     * the first report is the one kept: it is when the risk started.
     */
    public function reportCalvingOverdue(string $reportedAt): void
    {
        if ($this->isCurrent && $this->calvingOverdueReportedAt === null) {
            $this->calvingOverdueReportedAt = substr($reportedAt, 0, 10);
        }
    }

    public function getLossNotes(): ?string
    {
        return $this->lossNotes;
    }

    public function getEndDate(): ?string
    {
        return $this->endDate;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function getGestationStage(): ?GestationStage
    {
        return $this->gestationStage;
    }

    public function getGestationMonths(): ?float
    {
        return $this->gestationMonths;
    }

    /**
     * A re-check of the same gestation that states (or corrects) its stage and months.
     */
    public function restage(?GestationStage $gestationStage, ?float $gestationMonths): void
    {
        $this->gestationStage = $gestationStage;
        $this->gestationMonths = $gestationMonths;
        $this->estimatedDueDate = null;
    }

    /**
     * @return SireEntry[]
     */
    public function getSires(): array
    {
        return $this->sires;
    }

    /**
     * Get the confirmed sire, if one exists.
     */
    public function getConfirmedSire(): ?SireEntry
    {
        foreach ($this->sires as $sire) {
            if ($sire->isConfirmed()) {
                return $sire;
            }
        }
        return null;
    }

    /**
     * The pregnancy is explained by another service (registered afterwards, P16): it moves to that
     * order and its candidate sires are that order's bulls, confirmed only when there is one.
     *
     * @param list<SireEntry> $sires
     */
    public function reassignToService(int $serviceOrderId, array $sires): void
    {
        $this->serviceOrderId = $serviceOrderId;
        $this->sires = $sires;
    }

    /**
     * She got pregnant in an earlier service than the one she was checked in: the pregnancy moves
     * to that order and keeps every possible sire.
     */
    public function moveToService(int $serviceOrderId): void
    {
        $this->serviceOrderId = $serviceOrderId;
    }

    public function addSire(SireEntry $sire): void
    {
        $this->sires[] = $sire;
    }

    public function confirmSire(int $sireId): void
    {
        foreach ($this->sires as $key => $sire) {
            $this->sires[$key] = new SireEntry(
                $sire->getSireId(),
                $sire->getSireIdentification(),
                $sire->getSireId() === $sireId,
                $sire->getSemenSireId()
            );
        }
    }

    public function confirmSemenSire(int $semenSireId): void
    {
        foreach ($this->sires as $key => $sire) {
            $this->sires[$key] = new SireEntry(
                $sire->getSireId(),
                $sire->getSireIdentification(),
                $sire->getSemenSireId() === $semenSireId,
                $sire->getSemenSireId()
            );
        }
    }

    public function hasSireKey(string $sireKey): bool
    {
        foreach ($this->sires as $sire) {
            if ($sire->key() === $sireKey) {
                return true;
            }
        }

        return false;
    }

    /** Every sire stays a candidate: none of them is the father until someone confirms it. */
    public function unconfirmSires(): void
    {
        foreach ($this->sires as $key => $sire) {
            $this->sires[$key] = new SireEntry(
                $sire->getSireId(),
                $sire->getSireIdentification(),
                false,
                $sire->getSemenSireId()
            );
        }
    }

    /**
     * The female was sold pregnant: the gestation is no longer followed here, and it is neither a
     * success nor a loss.
     */
    public function closeBySale(string $date): void
    {
        $this->isCurrent = false;
        $this->success = null;
        $this->endDate = $date;
        $this->notes = 'Vendida preñada';
    }

    public function closeGestation(
        bool $success,
        string $endDate,
        ?string $notes = null,
        ?int $lossReasonId = null,
        ?string $lossNotes = null,
        ?float $lossGestationMonths = null
    ): void {
        $this->isCurrent = false;
        $this->success = $success;
        $this->endDate = $endDate;
        if ($notes !== null) {
            $this->notes = $notes;
        }

        if (!$success) {
            $this->lossReasonId = $lossReasonId;
            $this->lossNotes = $lossNotes;
            $this->lossGestationMonths = $lossGestationMonths;
        }
    }
}

