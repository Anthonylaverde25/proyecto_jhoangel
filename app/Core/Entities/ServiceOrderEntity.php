<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceMethod;
use App\Core\Enums\ServiceOrderKind;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\ValueObjects\ServiceOrderDiagnosisSummary;
use DateTimeImmutable;
use DateTimeInterface;

final class ServiceOrderEntity
{
    /** Days after the bull withdrawal from which a pregnancy is reliably detected at the chute. */
    public const SUGGESTED_DIAGNOSIS_DELAY_DAYS = 45;

    /** Days after the last insemination for the early scan of an AI service (DB9). */
    public const SUGGESTED_AI_DIAGNOSIS_DELAY_DAYS = 30;

    /**
     * @param int[] $maleCaravanIds
     * @param int[] $femaleCaravanIds
     * @param ServiceOrderHistoryEntity[] $history
     * @param array<int, array{female_caravan_id: int, exposed_from: ?string, exposed_until: ?string, exit_reason: ?string, joined_after_start: bool, reproductive_status?: ?string, diagnosed_at?: ?string, not_diagnosed_reason?: ?string, last_insemination_on?: ?string, planned_semen_item_id?: ?int, not_inseminated_reason?: ?string}> $femaleExposures
     */
    public function __construct(
        private readonly ?int $id,
        private readonly int $companyId,
        private readonly string $code,
        private ServiceOrderStatus $status,
        private string $plannedStartDate,
        private ?int $requestedByUserId = null,
        private ?int $reviewedByUserId = null,
        private ?int $approvedByUserId = null,
        private ?DateTimeInterface $reviewedAt = null,
        private ?DateTimeInterface $approvedAt = null,
        private ?DateTimeInterface $executedAt = null,
        private ?string $actualStartDate = null,
        private ?string $actualEndDate = null,
        private ?string $observations = null,
        private ?string $rejectionReason = null,
        private array $maleCaravanIds = [],
        private array $femaleCaravanIds = [],
        private array $history = [],
        private ?DateTimeInterface $createdAt = null,
        private ?DateTimeInterface $updatedAt = null,
        private string $serviceType = 'single',
        private bool $isControlledService = false,
        private array $femaleSireAssignments = [],
        private ?float $targetBullRatio = 3.0,
        private ?string $plannedEndDate = null,
        private ?float $finalPregnancyRate = null,
        private array $maleDetails = [],
        private array $bullReplacements = [],
        private array $allMaleCaravanIds = [],
        private array $femaleExposures = [],
        private ?string $diagnosisCompletedAt = null,
        private ?int $parentServiceOrderId = null,
        private ServiceMethod $serviceMethod = ServiceMethod::NATURAL,
        private ServiceOrderKind $kind = ServiceOrderKind::ISSUED,
        private ?int $employeeId = null,
        private ?string $assigneeName = null,
        private ?int $completedByEmployeeId = null,
        private ?string $completedByEmployeeName = null,
        private ?int $notifiedEmployeeId = null,
        private ?string $notifiedEmployeeName = null,
        private ?DateTimeInterface $notifiedAt = null
    ) {
        if (empty($this->allMaleCaravanIds)) {
            $this->allMaleCaravanIds = $this->maleCaravanIds;
        }
    }

    /**
     * Bulls of another order that were with this order's females while both services shared a
     * paddock (a juntada), each stay clipped to the days they were together. A stay with batch_id
     * is for that batch's females only: they stayed with those bulls after this order ended its service.
     *
     * @var list<array{male_caravan_id: int, identification: string, joined_at: string, retired_at: ?string, service_order_id: int, code: string, batch_id?: int}>
     */
    private array $joinedBullStays = [];

    public function getMaleDetails(): array
    {
        return $this->maleDetails;
    }

    /** @param list<array{male_caravan_id: int, identification: string, joined_at: string, retired_at: ?string, service_order_id: int, code: string, batch_id?: int}> $stays */
    public function withJoinedBullStays(array $stays): void
    {
        $this->joinedBullStays = $stays;
    }

    /** @return list<array{male_caravan_id: int, identification: string, joined_at: string, retired_at: ?string, service_order_id: int, code: string, batch_id?: int}> */
    public function getJoinedBullStays(): array
    {
        return $this->joinedBullStays;
    }

    /** @var array{paddock_id: ?int, paddock_name: ?string, ended_on: string}|null */
    private ?array $bullsLeftAlone = null;

    /** @param array{paddock_id: ?int, paddock_name: ?string, ended_on: string}|null $place */
    public function withBullsLeftAlone(?array $place): void
    {
        $this->bullsLeftAlone = $place;
    }

    /**
     * A natural service whose last females left while the bulls stayed: the service ended that day
     * (it goes on to the tacto) and the bulls are still there, until a withdrawal or a new order.
     *
     * @return array{paddock_id: ?int, paddock_name: ?string, ended_on: string}|null
     */
    public function getBullsLeftAlone(): ?array
    {
        return $this->status === ServiceOrderStatus::APPROVED && !$this->isControlledService() && !$this->isInsemination()
            ? $this->bullsLeftAlone
            : null;
    }

    public function getBullReplacements(): array
    {
        return $this->bullReplacements;
    }

    /**
     * Exposure window of every female of the order, keyed in list order.
     *
     * @return array<int, array{female_caravan_id: int, exposed_from: ?string, exposed_until: ?string, exit_reason: ?string, joined_after_start: bool}>
     */
    public function getFemaleExposures(): array
    {
        return $this->femaleExposures;
    }

    /**
     * The sire is known at the chute only when the order had a single bull all along: none
     * replaced, rotated or added, and no straws (AI). Otherwise null.
     */
    public function getSoleBullId(): ?int
    {
        if ($this->isInsemination() || $this->joinedBullStays !== []) {
            return null;
        }

        $bulls = array_values(array_unique(array_map('intval', $this->getAllMaleCaravanIds())));

        return count($bulls) === 1 ? $bulls[0] : null;
    }

    /**
     * Bulls that could have sired a pregnancy of this female: every bull whose stay in the order
     * overlapped her exposure, retired or replaced ones included. Unconfirmed candidates: when the
     * order had more than one bull, paternity is settled later, on the calf. Bulls of another order
     * that shared the paddock with her (a juntada) are candidates too, for the days they were together.
     *
     * @return int[]
     */
    public function getSireCandidateIdsFor(int $femaleId): array
    {
        if ($this->maleDetails === []) {
            return array_values(array_unique([
                ...$this->getAllMaleCaravanIds(),
                ...array_map(static fn (array $s): int => (int) $s['male_caravan_id'], $this->joinedBullStays),
            ]));
        }

        $exposedFrom = null;
        $exposedUntil = null;
        $exposedBatchId = null;
        foreach ($this->femaleExposures as $exposure) {
            if ((int) $exposure['female_caravan_id'] === $femaleId) {
                $exposedFrom = $exposure['exposed_from'] ?? null;
                $exposedUntil = $exposure['exposed_until'] ?? null;
                $exposedBatchId = $exposure['exposed_batch_id'] ?? null;
                break;
            }
        }

        $candidates = [];
        foreach ($this->maleDetails as $male) {
            $joinedAt = isset($male['joined_at']) ? substr((string) $male['joined_at'], 0, 10) : null;
            $retiredAt = isset($male['retired_at']) ? substr((string) $male['retired_at'], 0, 10) : null;

            $joinedBeforeSheLeft = $joinedAt === null || $exposedUntil === null || $joinedAt <= $exposedUntil;
            $leftAfterSheJoined = $retiredAt === null || $exposedFrom === null || $retiredAt >= $exposedFrom;
            if ($joinedBeforeSheLeft && $leftAfterSheJoined) {
                $candidates[] = (int) $male['male_caravan_id'];
            }
        }

        foreach ($this->joinedBullStays as $stay) {
            // A stay for one batch (its females stayed with those bulls after the service ended): only
            // hers, and her exit from the order does not end it.
            $forBatch = $stay['batch_id'] ?? null;
            if ($forBatch !== null && $forBatch !== $exposedBatchId) {
                continue;
            }
            $joinedBeforeSheLeft = $forBatch !== null || $exposedUntil === null || $stay['joined_at'] <= $exposedUntil;
            $leftAfterSheJoined = $stay['retired_at'] === null || $exposedFrom === null || $stay['retired_at'] >= $exposedFrom;
            if ($joinedBeforeSheLeft && $leftAfterSheJoined) {
                $candidates[] = (int) $stay['male_caravan_id'];
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * The days this female could have conceived in the order, from what happened (never the plan):
     * from her entry, or the first bull that was with her, to her exit, or the last bull that left
     * (the last insemination in AI without repaso). Ends no later than $onDate. Null when her entry
     * is unknown.
     *
     * @return array{from: string, until: string}|null
     */
    public function getServiceWindowFor(int $femaleId, string $onDate): ?array
    {
        $onDate = substr($onDate, 0, 10);
        $exposure = null;
        foreach ($this->femaleExposures as $row) {
            if ((int) $row['female_caravan_id'] === $femaleId) {
                $exposure = $row;
                break;
            }
        }

        $from = $exposure['exposed_from'] ?? $this->actualStartDate;
        if ($from === null) {
            return null;
        }
        $from = substr($from, 0, 10);
        $herUntil = isset($exposure['exposed_until']) ? substr((string) $exposure['exposed_until'], 0, 10) : null;

        // Another order's bulls also count: while the services were together, and after the order
        // ended its service for the females of a batch that stayed with them (which extends her days).
        $otherBulls = [];
        foreach ($this->joinedBullStays as $stay) {
            $forBatch = $stay['batch_id'] ?? null;
            if ($forBatch !== null && $forBatch !== ($exposure['exposed_batch_id'] ?? null)) {
                continue;
            }
            $otherBulls[] = ['joined_at' => $stay['joined_at'], 'retired_at' => $stay['retired_at']];
            if ($forBatch !== null && $herUntil !== null) {
                $herUntil = max($herUntil, $stay['retired_at'] ?? $onDate);
            }
        }

        $bullFrom = null;
        $bullUntil = null;
        foreach ([...$this->maleDetails, ...$otherBulls] as $male) {
            $joined = isset($male['joined_at']) ? substr((string) $male['joined_at'], 0, 10) : $from;
            $retired = isset($male['retired_at']) ? substr((string) $male['retired_at'], 0, 10) : $onDate;
            if ($joined > ($herUntil ?? $onDate) || $retired < $from) {
                continue;
            }
            $bullFrom = $bullFrom === null ? $joined : min($bullFrom, $joined);
            $bullUntil = $bullUntil === null ? $retired : max($bullUntil, $retired);
        }

        $until = $herUntil ?? $onDate;
        if ($this->isInsemination()) {
            // Straws first, repaso bulls after: she could conceive until the later of both.
            $lastStraw = isset($exposure['last_insemination_on']) ? substr((string) $exposure['last_insemination_on'], 0, 10) : null;
            $serviceEnd = max($lastStraw ?? '', $bullUntil ?? '');
            if ($serviceEnd !== '') {
                $until = min($until, $serviceEnd);
            }
        } elseif ($bullFrom !== null) {
            $from = max($from, $bullFrom);
            $until = min($until, (string) $bullUntil);
        }

        return ['from' => $from, 'until' => min($until, $onDate)];
    }

    /**
     * Where the pregnancy diagnosis stands, from the current verdict of every female.
     *
     * @param string|null $exposureEndsOn the day the open exposures are about to end (closing day)
     */
    public function getDiagnosisSummary(?string $exposureEndsOn = null): ServiceOrderDiagnosisSummary
    {
        return $this->isInsemination()
            ? ServiceOrderDiagnosisSummary::fromInseminatedFemales($this->femaleExposures, $this->hadRepasoBulls(), $exposureEndsOn)
            : ServiceOrderDiagnosisSummary::fromFemales($this->femaleExposures, $exposureEndsOn);
    }

    /**
     * The females the results of the order are read over: the ones that entered by decision, or all
     * of them when nobody was chosen.
     *
     * @return list<int>
     */
    public function getRatedFemaleIds(): array
    {
        $ids = static fn (array $exposures): array => array_values(array_map(
            static fn (array $exposure): int => (int) $exposure['female_caravan_id'],
            $exposures
        ));
        $chosen = array_filter(
            $this->femaleExposures,
            static fn (array $exposure): bool => ($exposure['entry_kind'] ?? null) !== ServiceEntryKind::UNPLANNED->value
        );

        return $ids($chosen !== [] ? $chosen : $this->femaleExposures);
    }

    /**
     * The same tally as getDiagnosisSummary(), over some of the order's females only.
     *
     * @param int[] $femaleIds
     */
    public function getDiagnosisSummaryFor(array $femaleIds): ServiceOrderDiagnosisSummary
    {
        $wanted = array_flip(array_map('intval', $femaleIds));
        $exposures = array_values(array_filter(
            $this->femaleExposures,
            static fn (array $exposure): bool => isset($wanted[(int) $exposure['female_caravan_id']])
        ));

        return $this->isInsemination()
            ? ServiceOrderDiagnosisSummary::fromInseminatedFemales($exposures, $this->hadRepasoBulls())
            : ServiceOrderDiagnosisSummary::fromFemales($exposures);
    }

    public function getServiceMethod(): ServiceMethod
    {
        return $this->serviceMethod;
    }

    public function getKind(): ServiceOrderKind
    {
        return $this->kind;
    }

    public function isRegistered(): bool
    {
        return $this->kind === ServiceOrderKind::REGISTERED;
    }

    /** A registered order created from an unplanned crossing or a conception outside its service (P13/P16). */
    private bool $unplanned = false;

    public function markUnplanned(): void
    {
        $this->unplanned = true;
    }

    public function isUnplanned(): bool
    {
        return $this->unplanned;
    }

    public function isInsemination(): bool
    {
        return $this->serviceMethod === ServiceMethod::AI;
    }

    /** Bulls in an AI order only come as repaso (IA10): any of them ever means the females were exposed. */
    public function hadRepasoBulls(): bool
    {
        return $this->isInsemination() && $this->getAllMaleCaravanIds() !== [];
    }

    /**
     * Where the inseminations of an AI order stand (semen S-B): derived, never stored. Null for a
     * natural order.
     *
     * @return array{females: int, inseminated: int, not_inseminated: int, last_insemination_on: ?string, repaso_bulls_active: int, had_repaso_bulls: bool}|null
     */
    public function getInseminationSummary(): ?array
    {
        if (!$this->isInsemination()) {
            return null;
        }

        $inseminated = 0;
        foreach ($this->femaleExposures as $female) {
            if (($female['last_insemination_on'] ?? null) !== null) {
                $inseminated++;
            }
        }

        return [
            'females' => count($this->femaleExposures),
            'inseminated' => $inseminated,
            'not_inseminated' => count($this->femaleExposures) - $inseminated,
            'last_insemination_on' => $this->getLastInseminationDate(),
            'repaso_bulls_active' => count($this->getActiveMaleCaravanIds()),
            'had_repaso_bulls' => $this->hadRepasoBulls(),
        ];
    }

    /** Latest live insemination of the whole order, or null before the first one. */
    public function getLastInseminationDate(): ?string
    {
        $dates = array_filter(array_map(
            static fn (array $female): ?string => $female['last_insemination_on'] ?? null,
            $this->femaleExposures
        ));

        return $dates === [] ? null : max($dates);
    }

    /**
     * The day of the latest tacto that counts in the order, or null before the first one.
     *
     * @param int[] $exceptFemaleIds females whose verdict is about to be stated again
     */
    public function getLastDiagnosisDate(array $exceptFemaleIds = []): ?string
    {
        $dates = [];
        foreach ($this->femaleExposures as $female) {
            $diagnosedAt = $female['diagnosed_at'] ?? null;
            if ($diagnosedAt !== null && !in_array((int) $female['female_caravan_id'], $exceptFemaleIds, true)) {
                $dates[] = substr((string) $diagnosedAt, 0, 10);
            }
        }

        return $dates === [] ? null : max($dates);
    }

    /**
     * Why the order cannot be closed on that day, or null: it closes with its verdicts, so never
     * before the latest one. Bulls that left earlier are recorded with their own withdrawal.
     *
     * @param int[] $exceptFemaleIds females whose verdict is about to be stated again
     */
    public function closingDayProblem(string $closingDate, array $exceptFemaleIds = []): ?string
    {
        $lastTacto = $this->getLastDiagnosisDate($exceptFemaleIds);
        if ($lastTacto === null || substr($closingDate, 0, 10) >= $lastTacto) {
            return null;
        }

        $day = (new DateTimeImmutable($lastTacto))->format('d/m/Y');
        $problem = "La fecha de cierre no puede ser anterior al último tacto de la orden ({$day}).";

        return $this->status === ServiceOrderStatus::APPROVED && $this->getActiveMaleCaravanIds() !== []
            ? "{$problem} Si los toros salieron antes, registrá su retiro con esa fecha y después cerrá la orden."
            : $problem;
    }

    public function getDiagnosisCompletedAt(): ?string
    {
        return $this->diagnosisCompletedAt;
    }

    public function getParentServiceOrderId(): ?int
    {
        return $this->parentServiceOrderId;
    }

    public function acceptsDiagnosis(): bool
    {
        return $this->status->acceptsDiagnosis();
    }

    /**
     * Suggested first day for the diagnosis: 45 days after the bulls left. Informative only.
     */
    public function getSuggestedDiagnosisDate(): ?string
    {
        if ($this->isInsemination()) {
            return $this->getSuggestedInseminationDiagnosisDate();
        }

        if ($this->actualEndDate === null || $this->status === ServiceOrderStatus::APPROVED) {
            return null;
        }

        return self::addDays($this->actualEndDate, self::SUGGESTED_DIAGNOSIS_DELAY_DAYS);
    }

    /**
     * DB9: an AI service is scanned 30 days after its last insemination; with repaso bulls, not
     * before 45 days after they left either.
     */
    private function getSuggestedInseminationDiagnosisDate(): ?string
    {
        $lastInsemination = $this->getLastInseminationDate();
        if ($lastInsemination === null) {
            return null;
        }

        $suggested = self::addDays($lastInsemination, self::SUGGESTED_AI_DIAGNOSIS_DELAY_DAYS);
        if ($this->hadRepasoBulls()) {
            if ($this->status === ServiceOrderStatus::APPROVED || $this->actualEndDate === null) {
                return null;
            }
            $suggested = max($suggested, self::addDays($this->actualEndDate, self::SUGGESTED_DIAGNOSIS_DELAY_DAYS));
        }

        return $suggested;
    }

    private static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable(substr($date, 0, 10)))->modify("+{$days} days")->format('Y-m-d');
    }

    public function getTargetBullRatio(): ?float
    {
        return $this->targetBullRatio;
    }

    public function getPlannedEndDate(): ?string
    {
        return $this->plannedEndDate;
    }

    public function getFinalPregnancyRate(): ?float
    {
        return $this->finalPregnancyRate;
    }

    public function getServiceType(): string
    {
        return $this->serviceType;
    }

    public function isControlledService(): bool
    {
        return $this->isControlledService;
    }

    /**
     * @return array
     */
    public function getFemaleSireAssignments(): array
    {
        return $this->femaleSireAssignments;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCompanyId(): int
    {
        return $this->companyId;
    }

    /** @var list<array{batch_id: int, batch_name: ?string, served_from: ?string, served_until: ?string, joined_after_start: bool, entry_kind: string, exit_reason: ?string}> */
    private array $servedBatches = [];

    /**
     * The batches the order serves or served, with their dates (P17), oldest first.
     *
     * @param list<array{batch_id: int, batch_name: ?string, served_from: ?string, served_until: ?string, joined_after_start: bool, entry_kind: string, exit_reason: ?string}> $rows
     */
    public function attachServedBatches(array $rows): void
    {
        $this->servedBatches = $rows;
    }

    /** @return list<array{batch_id: int, batch_name: ?string, served_from: ?string, served_until: ?string, joined_after_start: bool, entry_kind: string, exit_reason: ?string}> */
    public function getServedBatches(): array
    {
        return $this->servedBatches;
    }

    /**
     * A new order is planned on one batch (P17): saving it writes the batch's row in the served batches,
     * still without dates.
     */
    public function planOnBatch(int $batchId): void
    {
        if ($this->id !== null) {
            throw new \LogicException('Only a new service order is planned on a batch.');
        }

        $this->servedBatches = [[
            'batch_id' => $batchId,
            'batch_name' => null,
            'served_from' => null,
            'served_until' => null,
            'joined_after_start' => false,
            'entry_kind' => ServiceEntryKind::CHOSEN->value,
            'exit_reason' => null,
        ]];
    }

    /** The batch the order was started from: the first of its served batches. */
    public function getFirstServedBatchId(): ?int
    {
        return $this->servedBatches[0]['batch_id'] ?? null;
    }

    /** How a person names the order's batches: every batch it serves or served ("Vientres 1 + Vientres 2"). */
    public function getServedBatchesLabel(): ?string
    {
        $names = array_values(array_unique(array_filter(
            array_map(static fn (array $batch): ?string => $batch['batch_name'] ?? null, $this->servedBatches),
            static fn (?string $name): bool => $name !== null && $name !== ''
        )));

        return $names !== [] ? implode(' + ', $names) : null;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getStatus(): ServiceOrderStatus
    {
        return $this->status;
    }

    public function getRequestedByUserId(): ?int
    {
        return $this->requestedByUserId;
    }

    public function getReviewedByUserId(): ?int
    {
        return $this->reviewedByUserId;
    }

    public function getApprovedByUserId(): ?int
    {
        return $this->approvedByUserId;
    }

    public function getReviewedAt(): ?DateTimeInterface
    {
        return $this->reviewedAt;
    }

    public function getApprovedAt(): ?DateTimeInterface
    {
        return $this->approvedAt;
    }

    public function getExecutedAt(): ?DateTimeInterface
    {
        return $this->executedAt;
    }

    public function getPlannedStartDate(): string
    {
        return $this->plannedStartDate;
    }

    public function getActualStartDate(): ?string
    {
        return $this->actualStartDate;
    }

    public function getActualEndDate(): ?string
    {
        return $this->actualEndDate;
    }

    public function getObservations(): ?string
    {
        return $this->observations;
    }

    public function getRejectionReason(): ?string
    {
        return $this->rejectionReason;
    }

    /**
     * Returns only the active bulls currently serving in this order.
     *
     * @return int[]
     */
    public function getMaleCaravanIds(): array
    {
        return $this->getActiveMaleCaravanIds();
    }

    /**
     * @return int[]
     */
    public function getActiveMaleCaravanIds(): array
    {
        if (empty($this->maleDetails)) {
            return $this->maleCaravanIds;
        }

        $active = [];
        foreach ($this->maleDetails as $d) {
            if (($d['status'] ?? 'ACTIVE') === 'ACTIVE') {
                $active[] = (int) $d['male_caravan_id'];
            }
        }

        return $active;
    }

    /**
     * Returns all bulls that have ever participated in this service order.
     *
     * @return int[]
     */
    public function getAllMaleCaravanIds(): array
    {
        return !empty($this->allMaleCaravanIds) ? $this->allMaleCaravanIds : $this->maleCaravanIds;
    }

    /**
     * @return int[]
     */
    public function getFemaleCaravanIds(): array
    {
        return $this->femaleCaravanIds;
    }

    /**
     * @return ServiceOrderHistoryEntity[]
     */
    public function getHistory(): array
    {
        return $this->history;
    }

    public function getCreatedAt(): ?DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getEmployeeId(): ?int
    {
        return $this->employeeId;
    }

    public function getAssigneeName(): ?string
    {
        return $this->assigneeName;
    }

    public function getCompletedByEmployeeId(): ?int
    {
        return $this->completedByEmployeeId;
    }

    public function getCompletedByEmployeeName(): ?string
    {
        return $this->completedByEmployeeName;
    }

    public function getNotifiedEmployeeId(): ?int
    {
        return $this->notifiedEmployeeId;
    }

    public function getNotifiedEmployeeName(): ?string
    {
        return $this->notifiedEmployeeName;
    }

    public function getNotifiedAt(): ?DateTimeInterface
    {
        return $this->notifiedAt;
    }

    /** Only firm, still-open orders (in service or awaiting diagnosis) can be shared via WhatsApp. */
    public function canShareWhatsApp(): bool
    {
        return $this->status->isOpen();
    }

    /**
     * Assigns, reassigns, or clears (`null`) the responsible employee on an active service order.
     *
     * @throws ServiceOrderDomainException
     */
    public function assign(?int $employeeId, ?string $employeeName = null): void
    {
        if (!$this->status->isActive()) {
            throw ServiceOrderDomainException::domainError(
                "La orden {$this->code} está {$this->status->label()}: no se puede cambiar el responsable.",
                'NOT_ASSIGNABLE'
            );
        }

        $this->employeeId = $employeeId;
        $this->assigneeName = $employeeId !== null ? $employeeName : null;
    }

    /** Records which staff member completed the service/closure in the field (handover support). */
    public function recordCompletedBy(?int $employeeId): void
    {
        $this->completedByEmployeeId = $employeeId;
    }

    /**
     * Records that this firm, still-open service order was communicated via WhatsApp.
     *
     * @throws ServiceOrderDomainException
     */
    public function recordWhatsAppNotification(int $employeeId, ?DateTimeInterface $at = null): void
    {
        if (!$this->canShareWhatsApp()) {
            throw ServiceOrderDomainException::domainError(
                "La orden {$this->code} está {$this->status->label()}: sólo se comunican órdenes de servicio abiertas.",
                'ORDER_NOT_COMMUNICABLE'
            );
        }

        $this->notifiedEmployeeId = $employeeId;
        $this->notifiedAt = $at ?? new DateTimeImmutable();
    }

    /**
     * Transition to APPROVED (Approve order)
     *
     * @throws ServiceOrderDomainException
     */
    public function approve(int $userId): void
    {
        if ($this->status !== ServiceOrderStatus::DRAFT) {
            throw ServiceOrderDomainException::invalidStateTransition($this->status->value, ServiceOrderStatus::APPROVED->value);
        }

        if ($this->serviceMethod->needsBulls() && empty($this->maleCaravanIds)) {
            throw ServiceOrderDomainException::domainError("Cannot approve order without bulls");
        }

        if (empty($this->femaleCaravanIds)) {
            throw ServiceOrderDomainException::domainError("Cannot approve order without females");
        }

        if ($this->isControlledService) {
            $assignedFemales = array_column($this->femaleSireAssignments, 'female_caravan_id');
            foreach ($this->femaleCaravanIds as $femaleId) {
                if (!in_array($femaleId, $assignedFemales, true)) {
                    throw ServiceOrderDomainException::domainError("All females must be assigned a sire in a controlled service");
                }
            }
        }

        $this->status = ServiceOrderStatus::APPROVED;
        $this->approvedByUserId = $userId;
        $this->approvedAt = new DateTimeImmutable();
        $this->executedAt = new DateTimeImmutable();
        $this->actualStartDate = (new DateTimeImmutable())->format('Y-m-d');
    }

    /**
     * Transition to REJECTED
     *
     * @throws ServiceOrderDomainException
     */
    public function reject(int $userId, string $reason): void
    {
        if ($this->status !== ServiceOrderStatus::DRAFT) {
            throw ServiceOrderDomainException::invalidStateTransition($this->status->value, ServiceOrderStatus::REJECTED->value);
        }

        if (trim($reason) === '') {
            throw ServiceOrderDomainException::domainError("Rejection reason cannot be empty");
        }

        $this->status = ServiceOrderStatus::REJECTED;
        $this->rejectionReason = $reason;
        $this->reviewedByUserId = $userId;
        $this->reviewedAt = new DateTimeImmutable();
    }

    /**
     * The bulls left the batch before the closing: the service ended, the diagnosis goes on (APPROVED -> BULLS_WITHDRAWN).
     *
     * @throws ServiceOrderDomainException
     */
    public function withdrawBulls(string $withdrawalDate, ?string $observations = null): void
    {
        // The repaso bulls of an AI order leave the same way, and with them its service ends (IA10).
        $ended = $this->isInsemination() ? ServiceOrderStatus::SERVICE_ENDED : ServiceOrderStatus::BULLS_WITHDRAWN;
        if ($this->status !== ServiceOrderStatus::APPROVED) {
            throw ServiceOrderDomainException::invalidStateTransition($this->status->value, $ended->value);
        }

        $this->status = $ended;
        $this->actualEndDate = substr($withdrawalDate, 0, 10);
        $this->appendObservations($observations);
    }

    /**
     * Ends an AI service without closing the order, so the batch is free before the diagnosis
     * (APPROVED -> SERVICE_ENDED). With repaso bulls in the batch the end is their withdrawal.
     *
     * @throws ServiceOrderDomainException
     */
    public function endService(string $endDate, ?string $observations = null): void
    {
        if (!$this->isInsemination()) {
            throw ServiceOrderDomainException::domainError('Una monta natural termina al retirar la torada.');
        }
        if ($this->status !== ServiceOrderStatus::APPROVED) {
            throw ServiceOrderDomainException::invalidStateTransition($this->status->value, ServiceOrderStatus::SERVICE_ENDED->value);
        }
        if ($this->getActiveMaleCaravanIds() !== []) {
            throw ServiceOrderDomainException::domainError('Hay toros de repaso en el lote: el servicio termina al retirar la torada.');
        }

        $endDate = substr($endDate, 0, 10);
        $lastInsemination = $this->getLastInseminationDate();
        if ($lastInsemination !== null && $endDate < $lastInsemination) {
            throw ServiceOrderDomainException::domainError("El servicio no puede terminar antes de la última inseminación ({$lastInsemination}).");
        }

        $this->status = ServiceOrderStatus::SERVICE_ENDED;
        $this->actualEndDate = $endDate;
        $this->appendObservations($observations);
    }

    /**
     * Closes the order by its diagnosis (-> SUCCESS): every female has a final verdict, and the
     * pregnancy rate is fixed once, here, from the day of its last tacto on. An order still in
     * service ends its service the same day.
     *
     * @throws ServiceOrderDomainException
     */
    public function closeDiagnosis(string $closingDate, ?string $observations = null): void
    {
        if (!$this->status->acceptsDiagnosis()) {
            throw ServiceOrderDomainException::invalidStateTransition($this->status->value, ServiceOrderStatus::SUCCESS->value);
        }

        $closingDate = substr($closingDate, 0, 10);
        $dayProblem = $this->closingDayProblem($closingDate);
        if ($dayProblem !== null) {
            throw ServiceOrderDomainException::domainError($dayProblem);
        }

        $summary = $this->getDiagnosisSummary($closingDate);
        if ($summary->pendingCount() > 0) {
            throw ServiceOrderDomainException::pendingDiagnoses($summary->getPendingFemaleIds());
        }

        if ($this->status === ServiceOrderStatus::APPROVED) {
            $this->actualEndDate = $closingDate;
        }

        $this->status = ServiceOrderStatus::SUCCESS;
        $this->diagnosisCompletedAt = $closingDate;
        $this->finalPregnancyRate = $summary->pregnancyRate();
        $this->appendObservations($observations);
    }

    private function appendObservations(?string $observations): void
    {
        if ($observations === null || trim($observations) === '') {
            return;
        }

        $this->observations = $this->observations !== null && $this->observations !== ''
            ? "{$this->observations} | {$observations}"
            : $observations;
    }

    /**
     * Transition to CANCELLED
     *
     * @throws ServiceOrderDomainException
     */
    public function cancel(int $liveInseminations = 0): void
    {
        if ($liveInseminations > 0) {
            throw ServiceOrderDomainException::domainError(
                "La orden tiene {$liveInseminations} inseminación(es) vigente(s): anulalas antes de cancelarla."
            );
        }

        $allowed = [
            ServiceOrderStatus::PLANNED,
            ServiceOrderStatus::DRAFT,
            ServiceOrderStatus::APPROVED
        ];

        if (!in_array($this->status, $allowed, true)) {
            throw ServiceOrderDomainException::invalidStateTransition($this->status->value, ServiceOrderStatus::CANCELLED->value);
        }

        $this->status = ServiceOrderStatus::CANCELLED;
        $this->actualEndDate = (new DateTimeImmutable())->format('Y-m-d');
    }

    /**
     * Change status dynamically based on administrative selection.
     *
     * @throws ServiceOrderDomainException
     */
    public function changeStatus(ServiceOrderStatus $newStatus, int $userId, int $liveInseminations = 0): void
    {
        if ($this->status === $newStatus) {
            return;
        }

        // A planned order only starts ("Iniciar", which validates everything again) or is cancelled.
        if ($newStatus === ServiceOrderStatus::PLANNED || ($this->status === ServiceOrderStatus::PLANNED && $newStatus !== ServiceOrderStatus::CANCELLED)) {
            throw ServiceOrderDomainException::invalidStateTransition($this->status->value, $newStatus->value);
        }

        if ($newStatus === ServiceOrderStatus::APPROVED) {
            $this->approve($userId);
            return;
        }

        // Closing goes through the diagnosis, and the end of the service through the bull withdrawal:
        // an administrative patch cannot skip either.
        if ($newStatus === ServiceOrderStatus::SUCCESS || $newStatus->hasServiceEnded()) {
            throw ServiceOrderDomainException::domainError(
                $newStatus === ServiceOrderStatus::SUCCESS
                    ? 'Una orden de servicio se cierra con su diagnóstico de gestación ("Cerrar orden").'
                    : 'El servicio termina con "Retirar torada" (o "Terminar servicio" en una IA sin toros), que cierra la exposición.'
            );
        }

        if ($newStatus === ServiceOrderStatus::REJECTED) {
            $this->reject($userId, 'Status updated via administrative patch');
            return;
        }

        if ($newStatus === ServiceOrderStatus::CANCELLED) {
            $this->cancel($liveInseminations);
            return;
        }

        if ($newStatus === ServiceOrderStatus::DRAFT) {
            // Once the bulls left, the service happened: its exposures and verdicts stay.
            if ($this->status->hasServiceEnded() || $this->status === ServiceOrderStatus::SUCCESS) {
                throw ServiceOrderDomainException::invalidStateTransition($this->status->value, ServiceOrderStatus::DRAFT->value);
            }

            $this->status = ServiceOrderStatus::DRAFT;
            $this->approvedByUserId = null;
            $this->approvedAt = null;
            $this->executedAt = null;
            $this->actualStartDate = null;
            $this->actualEndDate = null;
        }
    }
}
