<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\BatchNameMode;
use App\Core\Enums\EntryOrderDeviationKind;
use App\Core\Enums\EntryOrderIncidentType;
use App\Core\Enums\EntryOrderStatus;
use App\Core\Enums\SexComposition;
use App\Core\Enums\TransferOrderKind;
use App\Core\Enums\ReferenceMode;
use App\Core\Enums\WeighingMode;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\ValueObjects\EntryDestinationPlan;
use App\Core\ValueObjects\EntryTroop;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The purchase of an external troop. It is born without caravans. Each official transit document
 * (DTE) declares how many head are on their way, and the caravans only exist once each animal is
 * received — written down on an ING-03 sheet at the chute or by hand.
 *
 * Nothing is received without its DTE (Res. SENASA 841/2025): older head recorded with the paper
 * still to come (a DTE without number nor date) stay marked "Sin DTE" until it is loaded.
 *
 * Once confirmed the status is never set by hand: it tells what the order is waiting for —
 * documents (AWAITING_DTE) or animals (IN_TRANSIT) — and follows the DTEs and receptions.
 * Whatever does not match the purchase is raised as an incident and never blocks the order.
 *
 * Its animals go to own batches declared by category line and sex (its destinations), declared with
 * the purchase or at the reception, and what no destination takes goes to its transit batch, which
 * only exists when something needs it.
 */
final class EntryOrderEntity
{
    private bool $troopReplaced = false;

    private EntryDestinationPlan $destinations;

    private bool $destinationsReplaced = false;

    /** @var list<array{batch_id: int, from: int, dte_label: string}> */
    private array $pendingCorrections = [];

    /**
     * @param EntryOrderDteEntity[] $dtes
     * @param EntryOrderIncidentEntity[] $incidents
     * @param TransferOrderHistoryEntity[] $history the same history line as the other orders
     * @param array<string, ?string> $names display names of what the ids point to
     * @param EntryOrderReceiptSheetEntity[] $receiptSheets the ING-03 sheets issued for its DTEs
     * @param EntryOrderDeviationEntity[] $deviations what it did differently from its plan
     */
    public function __construct(
        private readonly ?int $id,
        private readonly int $companyId,
        private readonly string $code,
        private readonly int $number,
        private EntryOrderStatus $status,
        private readonly TransferOrderKind $kind,
        private EntryTroop $troop,
        private ?string $batchName,
        private BatchNameMode $batchNameMode,
        private ?int $batchId,
        private readonly ?int $requestedByUserId,
        private ?DateTimeInterface $confirmedAt = null,
        private ?DateTimeInterface $printedAt = null,
        private ?DateTimeInterface $firstDteAt = null,
        private ?DateTimeInterface $closedAt = null,
        private ?string $closingReason = null,
        private array $dtes = [],
        private array $incidents = [],
        private readonly array $history = [],
        private readonly ?DateTimeInterface $createdAt = null,
        private readonly array $names = [],
        private array $receiptSheets = [],
        ?EntryDestinationPlan $destinations = null,
        private array $deviations = [],
        private ?int $employeeId = null,
        private ?int $completedByEmployeeId = null,
        private ?int $notifiedEmployeeId = null,
        private ?DateTimeInterface $notifiedAt = null
    ) {
        $this->destinations = $destinations ?? EntryDestinationPlan::none();
    }

    /**
     * A new order, always a draft: confirming it needs its transit batch when some animal has no
     * destination, which the factory creates.
     *
     * @throws EntryOrderDomainException
     */
    public static function draft(
        int $companyId,
        string $code,
        int $number,
        TransferOrderKind $kind,
        EntryTroop $troop,
        ?string $batchName,
        BatchNameMode $batchNameMode,
        ?int $requestedByUserId,
        ?EntryDestinationPlan $destinations = null,
        ?int $employeeId = null
    ): self {
        $destinations ??= EntryDestinationPlan::none();
        $destinations->assertValid($troop);

        return new self(
            id: null,
            companyId: $companyId,
            code: $code,
            number: $number,
            status: EntryOrderStatus::DRAFT,
            kind: $kind,
            troop: $troop,
            batchName: self::cleanBatchName($batchName),
            batchNameMode: $batchNameMode,
            batchId: null,
            requestedByUserId: $requestedByUserId,
            destinations: $destinations,
            employeeId: $employeeId
        );
    }

    /**
     * Rewrites a draft: anything the purchase declares can still change, its destinations too.
     * Destinations the new troop no longer admits are dropped (a line that is gone, a sex the troop
     * no longer brings) and returned, to tell the user.
     *
     * @return list<EntryOrderDestinationEntity> the destinations dropped
     *
     * @throws EntryOrderDomainException
     */
    public function updateDraft(EntryTroop $troop, ?string $batchName, BatchNameMode $batchNameMode, ?EntryDestinationPlan $destinations = null): array
    {
        if (!$this->status->isEditable()) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()}: sólo un borrador se puede modificar.",
                'NOT_EDITABLE'
            );
        }

        ['plan' => $plan, 'dropped' => $dropped] = ($destinations ?? $this->destinations)->adjustedTo($troop);
        $plan->assertValid($troop);

        $this->troop = $troop;
        $this->batchName = self::cleanBatchName($batchName);
        $this->batchNameMode = $batchNameMode;
        $this->destinations = $plan;
        $this->troopReplaced = true;
        $this->destinationsReplaced = true;

        return $dropped;
    }

    /**
     * Whether some animal the troop can bring has no destination: it goes to the transit batch.
     */
    public function needsTransitBatch(): bool
    {
        return !$this->destinations->coversAll($this->troop);
    }

    /**
     * The batches a head of this order can end up in: its destinations, and the transit batch when
     * something goes there.
     *
     * @return list<int>
     */
    public function possibleBatchIds(): array
    {
        $ids = $this->destinations->batchIds();

        if ($this->batchId !== null && $this->needsTransitBatch()) {
            $ids[] = $this->batchId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Where a received animal of this line, breed and sex goes: its destination, else the transit
     * batch.
     *
     * @throws EntryOrderDomainException
     */
    public function batchFor(?EntryOrderCategoryEntity $line, ?int $breedPosition, AnimalSex $sex): int
    {
        $batchId = $this->destinationFor($line, $breedPosition, $sex) ?? $this->batchId;

        if ($batchId === null) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} no tiene dónde recibir ese animal: definí su destino o un lote de tránsito.",
                'DESTINATION_MISSING',
                'destinations'
            );
        }

        return $batchId;
    }

    /**
     * The own batch the distribution sends an animal of this line, breed and sex to; null when no
     * rule takes it (it goes to the transit batch).
     */
    public function destinationFor(?EntryOrderCategoryEntity $line, ?int $breedPosition, AnimalSex $sex): ?int
    {
        return $line !== null ? $this->destinations->batchFor($line->getPosition(), $breedPosition, $sex) : null;
    }

    /**
     * Changes where the animals go from now on. Animals already received stay where they are.
     * What is left without a destination goes to the transit batch, created by the reception that
     * first needs it (named as given here, or after the order). A confirmed purchase that changes
     * a plan it had records a PLAN deviation (with `$reason`, optional); the first destination of
     * one confirmed without any is just its plan.
     *
     * @param array<int, string> $batchNames the names of the new plan's batches, by id
     *
     * @throws EntryOrderDomainException
     */
    public function redistribute(
        EntryDestinationPlan $destinations,
        ?string $transitBatchName,
        ?string $reason = null,
        ?int $userId = null,
        ?string $dteNumber = null,
        array $batchNames = []
    ): void
    {
        $open = $this->status === EntryOrderStatus::DRAFT || $this->status->acceptsReception() || $this->status->awaitsIdentification();

        if (!$open) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()}: ya no recibe hacienda, su destino no cambia.",
                'ENTRY_ORDER_NOT_RECEIVING'
            );
        }

        $destinations->assertValid($this->troop);

        // A confirmed purchase that changes its plan leaves it written: what it said, what it says now.
        // One confirmed without a destination ("Definir al recibir") had no plan to deviate from: the
        // first destination, decided at a reception or afterwards, is the plan, not a deviation.
        if ($this->status !== EntryOrderStatus::DRAFT && !$this->destinations->isEmpty() && !$destinations->equals($this->destinations)) {
            $this->deviations[] = EntryOrderDeviationEntity::record(
                EntryOrderDeviationKind::PLAN,
                $this->planLabel($this->destinations),
                $this->planLabel($destinations, $batchNames),
                null,
                null,
                0,
                ['before' => self::rulesOf($this->destinations), 'after' => self::rulesOf($destinations)],
                $reason,
                $dteNumber,
                $userId
            );
        }

        $this->destinations = $destinations;
        $this->destinationsReplaced = true;

        $name = self::cleanBatchName($transitBatchName);

        if ($name !== null) {
            $this->batchName = $name;
            $this->batchNameMode = BatchNameMode::CUSTOM;
        }

    }

    /**
     * Whether a confirmed order still lacks the transit batch its destinations need.
     */
    public function lacksTransitBatch(): bool
    {
        return $this->status !== EntryOrderStatus::DRAFT && $this->needsTransitBatch() && $this->batchId === null;
    }

    /**
     * The transit batch created after the purchase was confirmed: by a redistribution that left
     * animals without a destination, or by the first reception that needs it.
     */
    public function attachTransitBatch(int $batchId): void
    {
        $this->batchId = $batchId;
    }

    /**
     * The transit batch is about to be created without a name given at the purchase: it takes the
     * order's code ("Tránsito EN-20261119-0001"), which no other batch has.
     */
    public function nameTransitBatchAfterOrder(): void
    {
        if ($this->batchName === null) {
            $this->batchName = "Tránsito {$this->code}";
            $this->batchNameMode = BatchNameMode::CUSTOM;
        }
    }

    /**
     * A draft may lack anything but its origin. Closing the purchase needs the whole troop and valid
     * destinations. Where the animals go may be left to the reception ("Definir al recibir").
     *
     * @throws EntryOrderDomainException
     */
    public function assertReadyToConfirm(): void
    {
        if ($this->status !== EntryOrderStatus::DRAFT) {
            throw EntryOrderDomainException::invalidStateTransition($this->status->label(), EntryOrderStatus::AWAITING_DTE->label());
        }

        // A registered entry is weighed at the chute: no estimated weight is demanded.
        $this->troop->assertComplete($this->kind === TransferOrderKind::REGISTERED);
        $this->destinations->assertValid($this->troop);

    }

    /**
     * Draft → awaiting DTE. The purchase is closed. When some animal has no destination, its transit
     * batch is created now if it was named, or else by the first reception that needs it.
     *
     * @throws EntryOrderDomainException
     */
    public function confirm(?int $transitBatchId): void
    {
        $this->assertReadyToConfirm();

        if ($transitBatchId !== null && !$this->needsTransitBatch()) {
            throw new \LogicException('A transit batch is only created when some animal has no destination.');
        }

        $this->batchId = $transitBatchId;
        $this->status = EntryOrderStatus::AWAITING_DTE;
        $this->confirmedAt = new DateTimeImmutable();
    }

    /**
     * Records a DTE: how many head are on their way. A DTE with more head than bought is recorded
     * anyway: the difference is raised as an incident, and the head the order declared are left
     * as they were. Without number it is a group of head moving with the paper still to come.
     *
     * @return EntryOrderIncidentEntity[] the incidents this DTE raised
     *
     * @throws EntryOrderDomainException
     */
    public function recordDte(EntryOrderDteEntity $dte, ?int $userId = null, ?string $excessReason = null): array
    {
        if (!$this->status->acceptsDte()) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()} y no admite más DTE.",
                'ENTRY_ORDER_NOT_ACCEPTING_DTE'
            );
        }

        if ($dte->getHeadCount() < 1) {
            throw EntryOrderDomainException::invalid('El DTE tiene que declarar al menos una cabeza.', 'HEAD_COUNT_INVALID', 'head_count');
        }

        if ($dte->getDteNumber() !== null) {
            $this->assertDteNumberIsNew($dte->getDteNumber());
        }

        $before = $this->declaredCount();
        $this->dtes[] = $dte;
        $raised = $this->raiseHeadExcess($before, $dte->getDteNumber(), "con el {$dte->label()}", $userId, $excessReason);

        if ($dte->isDocumented()) {
            $this->firstDteAt ??= new DateTimeImmutable();
        }

        $this->refreshStatus();

        return $raised;
    }

    /**
     * The paper of head that moved without it. Allowed in any status but cancelled, also days after
     * the order closed: nothing is lost by having it late. The DTE declares what it declares, and
     * what differs from what happened is raised, never blocked: fewer head than received are an
     * arrival excess; more are in transit while the order receives, and otherwise did not arrive.
     *
     * @return array{raised: EntryOrderIncidentEntity[], no_longer_differ: EntryOrderIncidentEntity[]}
     *
     * @throws EntryOrderDomainException
     */
    public function attachDteDocument(int $dteId, string $dteNumber, string $dteDate, int $headCount, ?string $observations, ?int $userId = null, ?string $excessReason = null): array
    {
        if ($this->status === EntryOrderStatus::CANCELLED) {
            throw EntryOrderDomainException::invalid("La orden {$this->code} está {$this->status->label()} y no admite DTE.", 'ENTRY_ORDER_NOT_ACCEPTING_DTE');
        }

        $dte = $this->findDte($dteId);

        if ($dte->isDocumented()) {
            throw EntryOrderDomainException::invalid("Este ingreso ya tiene el {$dte->label()}.", 'DTE_ALREADY_ATTACHED', 'dte_number');
        }

        if ($headCount < 1) {
            throw EntryOrderDomainException::invalid('El DTE tiene que declarar al menos una cabeza.', 'HEAD_COUNT_INVALID', 'head_count');
        }

        $this->assertDteNumberIsNew($dteNumber);

        $before = $this->declaredCount();
        $excessBefore = $dte->excessCount();
        $dte->attachDocument($dteNumber, $dteDate, $headCount, $observations);
        $this->firstDteAt ??= new DateTimeImmutable();

        $raised = $this->raiseHeadExcess($before, $dteNumber, "con el {$dte->label()}", $userId, $excessReason);
        $excess = $dte->excessCount() - $excessBefore;

        if ($excess > 0) {
            $raised[] = $this->raiseIncident(
                EntryOrderIncidentType::ARRIVAL_EXCESS,
                self::withReason("El {$dte->label()} declara {$headCount} cabezas; llegaron {$dte->receivedCount()} (+{$excess}).", $excessReason),
                ['declared' => $headCount, 'received' => $dte->receivedCount(), 'excess' => $excess, 'caravans' => [], 'receipt_sheet' => null, 'reason' => $excessReason],
                $dteNumber,
                $userId
            );
        }

        // Nothing more arrives on an order that stopped receiving: what the paper adds did not come.
        if (!$this->status->acceptsReception() && $dte->pendingCount() > 0) {
            $raised[] = $this->declareMissing($dte, $dte->pendingCount(), "El {$dte->label()} declara más cabezas que las recibidas", $userId);

            if (!$this->status->awaitsIdentification()) {
                $this->finish();
            }
        }

        $noLongerDiffer = array_values(array_filter($this->incidents, fn (EntryOrderIncidentEntity $i) => $i->getId() !== null && $i->isOpen()
            && $i->getType() === EntryOrderIncidentType::EXCESS_HEAD && $this->declaredCount() <= (int) $this->troop->headCount));

        $this->refreshStatus();

        return ['raised' => $raised, 'no_longer_differ' => $noLongerDiffer];
    }

    /**
     * @throws EntryOrderDomainException
     */
    private function assertDteNumberIsNew(string $dteNumber): void
    {
        if ($this->findDteByNumber($dteNumber) !== null) {
            throw EntryOrderDomainException::invalid("El DTE {$dteNumber} ya está cargado en esta orden.", 'DTE_DUPLICATED', 'dte_number');
        }
    }

    /**
     * Corrects the head a DTE declares, when they were loaded wrong. Never below what was already
     * received or declared missing on it: more animals than the paper says is an excess to settle
     * with the provider, not a loading mistake. Open incidents are left open — someone writes down
     * how they were settled — but the ones the correction left without a difference are returned.
     *
     * @return array{raised: EntryOrderIncidentEntity[], no_longer_differ: EntryOrderIncidentEntity[], from: int}
     *
     * @throws EntryOrderDomainException
     */
    public function correctDteHeadCount(int $dteId, int $headCount, string $reason, ?int $userId = null): array
    {
        if (!$this->status->acceptsReception()) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()}: sus cabezas ya no se corrigen.",
                'ORDER_NOT_RECEIVING'
            );
        }

        $dte = $this->findDte($dteId);

        if ($headCount < 1) {
            throw EntryOrderDomainException::invalid('El DTE tiene que declarar al menos una cabeza.', 'HEAD_COUNT_INVALID', 'head_count');
        }

        if ($headCount < $dte->accountedCount()) {
            throw EntryOrderDomainException::invalid(
                "El {$dte->label()} ya tiene {$dte->receivedCount()} recibidas y {$dte->getMissingHeadCount()} que no llegarán: "
                . "no puede declarar menos de {$dte->accountedCount()} cabezas.",
                'HEAD_COUNT_BELOW_ACCOUNTED',
                'head_count'
            );
        }

        if ($headCount === $dte->getHeadCount()) {
            throw EntryOrderDomainException::invalid("El {$dte->label()} ya declara {$headCount} cabezas.", 'HEAD_COUNT_UNCHANGED', 'head_count');
        }

        if (trim($reason) === '') {
            throw EntryOrderDomainException::reasonRequired('corregir las cabezas del DTE');
        }

        $from = $dte->getHeadCount();
        $before = $this->declaredCount();
        $dte->correctHeadCount($headCount);
        $raised = $this->raiseHeadExcess($before, $dte->getDteNumber(), "con la corrección del {$dte->label()}", $userId, $reason);

        $noLongerDiffer = array_values(array_filter($this->incidents, fn (EntryOrderIncidentEntity $i) => $i->getId() !== null && $i->isOpen() && (
            ($i->getType() === EntryOrderIncidentType::ARRIVAL_EXCESS && self::sameDte($i, $dte) && $dte->excessCount() === 0)
            || ($i->getType() === EntryOrderIncidentType::EXCESS_HEAD && $this->declaredCount() <= (int) $this->troop->headCount)
        )));

        $this->refreshStatus();

        return ['raised' => $raised, 'no_longer_differ' => $noLongerDiffer, 'from' => $from];
    }

    /**
     * Animals of a DTE arrived. Two ways:
     *
     *  - By head (`$receivedHeads`, the manual reception): the person confirms how many head
     *    arrived, and that closes the DTE. Fewer than in transit are declared as never arriving,
     *    more are an arrival excess: either way an incident, never a block. Caravans written with
     *    it are optional; the head without one stay "uncaravaned" until their caravan is written.
     *  - By caravan (an ING-03 sheet, or caravans written later): each line is a caravan, already
     *    created by the caller. It first identifies head already received without caravan, and
     *    only the rest are new head. Head of the DTE left out stay in transit unless declared as
     *    never arriving, with a reason. On a closed order caravans can only identify head received.
     *
     * More animals than the DTE declares, or more of a sex, of a category line or of a counted
     * breed than the order declares, are received anyway and raised as incidents.
     *
     * The head counted are pending in the batches they went to, as declared at the chute
     * (`$headsByBatch`); with a single batch possible they all go there. Each caravan takes a
     * pending head of its own batch; one that takes it from another batch is kept in
     * pendingCorrections(): the split declared was off.
     *
     * @param EntryOrderAnimalEntity[] $animals
     * @param list<int> $caravanBatchIds the batch each animal was created in, in the same order
     * @param array<int, int> $headsByBatch batch id → head counted that went there
     * @param list<int> $receptionBatchIds batches the reception named by itself (distributed by
     *        animal), already checked: they take head too, beyond the order's distribution
     * @return EntryOrderIncidentEntity[] the incidents this reception raised
     *
     * @throws EntryOrderDomainException
     */
    public function receive(
        EntryOrderDteEntity $dte,
        array $animals,
        int $missingHead,
        ?string $reason,
        ?int $userId,
        ?string $sheetLabel = null,
        ?int $receivedHeads = null,
        array $caravanBatchIds = [],
        array $headsByBatch = [],
        ?string $receivedAt = null,
        array $receptionBatchIds = []
    ): array {
        if (!in_array($dte, $this->dtes, true)) {
            throw EntryOrderDomainException::invalid('El DTE no pertenece a esta orden.', 'DTE_NOT_IN_ORDER', 'dte_id');
        }

        $this->assertReceives($dte, count($animals), $receivedHeads);

        if ($animals === [] && $missingHead === 0 && $receivedHeads === null) {
            throw EntryOrderDomainException::invalid('La recepción no trae ninguna caravana.', 'NOTHING_TO_RECEIVE');
        }

        $reason = trim((string) $reason);
        // As given: the default written below for missing head is not a reason for an excess.
        $givenReason = $reason !== '' ? $reason : null;

        if ($receivedHeads === null && $missingHead > 0 && $reason === '') {
            throw EntryOrderDomainException::reasonRequired('declarar cabezas que no llegarán a');
        }

        $pendingBefore = $dte->pendingCount();
        $excessBefore = $dte->excessCount();
        $bySexBefore = [
            AnimalSex::MALE->value => $this->receivedCountBySex(AnimalSex::MALE->value),
            AnimalSex::FEMALE->value => $this->receivedCountBySex(AnimalSex::FEMALE->value),
        ];
        $byLineBefore = $this->receivedByCountedLine();

        if ($receivedHeads !== null) {
            $dte->countHeads($receivedHeads, $this->splitOfHeads($receivedHeads, $headsByBatch, $receptionBatchIds), $receivedAt ?? (new DateTimeImmutable())->format('Y-m-d'));
        }

        // A caravan first identifies a head already received; only the rest is a new head.
        $batchIds = $caravanBatchIds !== [] ? $caravanBatchIds : array_fill(0, count($animals), (int) $this->batchId);
        $this->pendingCorrections = array_map(
            fn (array $c) => [...$c, 'dte_label' => $dte->label()],
            $dte->identify(array_values($batchIds))
        );

        foreach ($animals as $animal) {
            $dte->addAnimal($animal);
        }

        if ($receivedHeads !== null) {
            // Confirming the head closes the DTE: what did not come will not come.
            $missingHead = max(0, $pendingBefore - $receivedHeads);
            $reason = $reason !== '' ? $reason : "Se recibieron {$receivedHeads} de {$pendingBefore} cabezas en tránsito";
        }

        if ($missingHead > $dte->pendingCount()) {
            throw EntryOrderDomainException::invalid(
                "Al {$dte->label()} le quedan {$dte->pendingCount()} cabezas en tránsito: no pueden faltar {$missingHead}.",
                'MISSING_EXCEEDS_PENDING',
                'missing_head_count'
            );
        }

        $raised = [];

        if ($missingHead > 0) {
            $raised[] = $this->declareMissing($dte, $missingHead, $reason, $userId);
        }

        $excess = $dte->excessCount() - $excessBefore;

        if ($excess > 0) {
            // Counted head have no caravan to name: only the caravans written are listed.
            $tags = $receivedHeads === null
                ? array_map(fn (EntryOrderAnimalEntity $a) => $a->getIdentification(), array_slice($animals, -$excess))
                : [];
            $where = $sheetLabel !== null ? " (hoja {$sheetLabel})" : '';

            $raised[] = $this->raiseIncident(
                EntryOrderIncidentType::ARRIVAL_EXCESS,
                self::withReason(
                    "El {$dte->label()} declara {$dte->getHeadCount()} cabezas; llegaron {$dte->receivedCount()} (+{$excess}){$where}"
                        . ($tags !== [] ? ': ' . implode(', ', $tags) : '') . '.',
                    $givenReason
                ),
                ['declared' => $dte->getHeadCount(), 'received' => $dte->receivedCount(), 'excess' => $excess, 'caravans' => $tags, 'receipt_sheet' => $sheetLabel, 'reason' => $givenReason],
                $dte->getDteNumber(),
                $userId
            );
        }

        // More of a sex than declared: only when the purchase said how many of each.
        if ($this->troop->sexComposition === SexComposition::MIXED && !$this->troop->sexSplitUndeclared()) {
            $sexes = [
                [AnimalSex::MALE->value, (int) $this->troop->maleCount, 'machos', EntryOrderIncidentType::EXCESS_MALES],
                [AnimalSex::FEMALE->value, (int) $this->troop->femaleCount, 'hembras', EntryOrderIncidentType::EXCESS_FEMALES],
            ];

            foreach ($sexes as [$sex, $declared, $word, $type]) {
                $after = $this->receivedCountBySex($sex);

                foreach (self::excessOf($declared, $bySexBefore[$sex], $after) as $over) {
                    $raised[] = $this->raiseIncident(
                        $type,
                        "Se declararon {$declared} {$word}; con esta recepción del {$dte->label()} llegaron {$after} (+{$over}).",
                        ['declared' => $declared, 'received' => $after, 'excess' => $over],
                        $dte->getDteNumber(),
                        $userId
                    );
                }
            }
        }

        array_push($raised, ...$this->raiseLineExcesses($byLineBefore, $dte, $userId));

        $this->refreshStatus();

        return $raised;
    }

    /**
     * Caravans received on each line the purchase counted: its category lines (when it bought
     * several), the breeds it said how many head of, and the males and females of a breed when it
     * said them. Keys "category:N", "breed:N" and "breedsex:N:M|H".
     *
     * @return array<string, int>
     */
    private function receivedByCountedLine(): array
    {
        $counts = [];

        if (count($this->troop->categories) > 1) {
            foreach ($this->troop->categoriesByPosition() as $position => $line) {
                if ($line->getHeadCount() !== null) {
                    $counts["category:{$position}"] = $this->receivedCountByCategory($position);
                }
            }
        }

        foreach ($this->troop->breedsByPosition() as $position => $breed) {
            if ($breed->getHeadCount() !== null) {
                $counts["breed:{$position}"] = $this->receivedCountByBreed($position);
            }

            if ($breed->hasSexCounts()) {
                foreach ([AnimalSex::MALE->value, AnimalSex::FEMALE->value] as $sex) {
                    $counts["breedsex:{$position}:{$sex}"] = $this->receivedCountByBreedAndSex($position, $sex);
                }
            }
        }

        return $counts;
    }

    /**
     * More caravans of a category line, or of a counted breed, than the purchase declared: raised
     * for the seller the way more of a sex is. Head received without caravan have no category or
     * breed yet: they count once their caravans are written.
     *
     * @param array<string, int> $before what receivedByCountedLine() said before this reception
     * @return EntryOrderIncidentEntity[]
     */
    private function raiseLineExcesses(array $before, EntryOrderDteEntity $dte, ?int $userId): array
    {
        $raised = [];
        $categories = $this->troop->categoriesByPosition();
        $breeds = $this->troop->breedsByPosition();

        foreach ($this->receivedByCountedLine() as $key => $after) {
            [$kind, $position, $sex] = [...explode(':', $key), null];
            $position = (int) $position;

            if ($kind === 'category') {
                $line = $categories[$position];
                $declared = (int) $line->getHeadCount();
                $what = (string) $line->getCategoryName();
                $type = EntryOrderIncidentType::EXCESS_CATEGORY;
                $metadata = ['category_position' => $position];
            } else {
                $breed = $breeds[$position];
                $of = $breed->getCategoryPosition() !== null ? ($categories[$breed->getCategoryPosition()] ?? null)?->getCategoryName() : null;
                $type = EntryOrderIncidentType::EXCESS_BREED;
                $metadata = ['breed_position' => $position];

                if ($kind === 'breedsex') {
                    // "Angus machos (Ternero)": more of a sex of a breed than the purchase said.
                    $declared = (int) ($sex === AnimalSex::MALE->value ? $breed->getMaleCount() : $breed->getFemaleCount());
                    $what = $breed->getLabel() . ($sex === AnimalSex::MALE->value ? ' machos' : ' hembras') . ($of !== null ? " ({$of})" : '');
                    $metadata['sex'] = $sex;
                } else {
                    $declared = (int) $breed->getHeadCount();
                    $what = $breed->getLabel() . ($of !== null ? " ({$of})" : '');
                }
            }

            foreach (self::excessOf($declared, $before[$key] ?? 0, $after) as $over) {
                $raised[] = $this->raiseIncident(
                    $type,
                    "Se compraron {$declared} {$what}; con esta recepción del {$dte->label()} llegaron {$after} (+{$over}).",
                    [...$metadata, 'declared' => $declared, 'received' => $after, 'excess' => $over],
                    $dte->getDteNumber(),
                    $userId
                );
            }
        }

        return $raised;
    }

    /**
     * The batches the head counted went to: as declared, or all to the only batch possible.
     *
     * @param array<int, int> $headsByBatch
     * @param list<int> $receptionBatchIds
     * @return array<int, int>
     *
     * @throws EntryOrderDomainException
     */
    private function splitOfHeads(int $receivedHeads, array $headsByBatch, array $receptionBatchIds = []): array
    {
        $possible = array_values(array_unique([...$this->possibleBatchIds(), ...$receptionBatchIds]));
        $headsByBatch = array_filter($headsByBatch, fn (int $count) => $count > 0);

        if ($headsByBatch === []) {
            if ($receivedHeads === 0) {
                return [];
            }

            if (count($possible) !== 1) {
                throw EntryOrderDomainException::invalid(
                    'La hacienda va a más de un lote: indicá cuántas cabezas fueron a cada uno.',
                    'PENDING_SPLIT_REQUIRED',
                    'heads_by_batch'
                );
            }

            return [$possible[0] => $receivedHeads];
        }

        foreach (array_keys($headsByBatch) as $batchId) {
            if (!in_array($batchId, $possible, true)) {
                throw EntryOrderDomainException::invalid(
                    'Una parte de las cabezas va a un lote que no es destino de esta orden.',
                    'PENDING_SPLIT_UNKNOWN_BATCH',
                    'heads_by_batch'
                );
            }
        }

        $sum = array_sum($headsByBatch);

        if ($sum !== $receivedHeads) {
            throw EntryOrderDomainException::invalid(
                "Las cabezas por lote suman {$sum}, pero se recibieron {$receivedHeads}.",
                'PENDING_SPLIT_MISMATCH',
                'heads_by_batch'
            );
        }

        return $headsByBatch;
    }

    /**
     * Caravans of the last reception that took a head pending in another batch than their own:
     * the split declared at the chute was off. Told to the user, never blocking.
     *
     * @return list<array{batch_id: int, from: int, dte_label: string}>
     */
    public function pendingCorrections(): array
    {
        return $this->pendingCorrections;
    }

    /**
     * Head received without caravan that will never get one: they died or were lost before the
     * chute wrote their caravan. They stop counting in their batch, stay received, and an incident
     * keeps the reason. With no head left to identify, the order closes.
     *
     * @throws EntryOrderDomainException
     */
    public function writeOffPending(int $dteId, int $batchId, int $head, string $reason, ?int $userId): EntryOrderIncidentEntity
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw EntryOrderDomainException::reasonRequired('dar de baja cabezas por identificar en');
        }

        $dte = $this->findDte($dteId);
        $dte->writeOff($batchId, $head);
        $words = $head === 1 ? 'cabeza recibida sin caravana se dio' : 'cabezas recibidas sin caravana se dieron';
        $where = $dte->batchName($batchId) !== null ? " del lote {$dte->batchName($batchId)}" : '';

        $incident = $this->raiseIncident(
            EntryOrderIncidentType::HEAD_WRITTEN_OFF,
            "{$head} {$words} de baja{$where} ({$dte->label()}). Motivo: {$reason}",
            ['count' => $head, 'batch_id' => $batchId, 'reason' => $reason],
            $dte->getDteNumber(),
            $userId
        );

        $this->refreshStatus();

        return $incident;
    }

    /**
     * Caravans of a reception that arrived of a breed the purchase does not declare: they are
     * received with it, and the difference is left to settle with the provider.
     *
     * @param array<string, string> $caravans caravan → the breed and coat written for it
     */
    public function reportBreedMismatch(EntryOrderDteEntity $dte, array $caravans, ?string $sheetLabel, ?int $userId): EntryOrderIncidentEntity
    {
        $where = $sheetLabel !== null ? " (hoja {$sheetLabel})" : '';
        $listed = implode(', ', array_map(fn (string $tag, string $breed) => "{$tag} ({$breed})", array_keys($caravans), $caravans));
        $count = count($caravans);

        return $this->raiseIncident(
            EntryOrderIncidentType::BREED_MISMATCH,
            "En el {$dte->label()}{$where} " . ($count === 1 ? 'llegó 1 caravana' : "llegaron {$count} caravanas")
                . " de una raza que la compra no declara: {$listed}.",
            ['caravans' => array_keys($caravans), 'breeds' => $caravans, 'receipt_sheet' => $sheetLabel],
            $dte->getDteNumber(),
            $userId
        );
    }

    /**
     * Caravans of a breed the purchase declared for another category ("a heifer that came Hereford,
     * the breed of the cows"): received as they are, raised for the seller.
     *
     * @param array<string, string> $caravans tag → "Hereford Pampa en Vaquillona"
     */
    public function reportBreedOfOtherCategory(EntryOrderDteEntity $dte, array $caravans, ?string $sheetLabel, ?int $userId): EntryOrderIncidentEntity
    {
        $where = $sheetLabel !== null ? " (hoja {$sheetLabel})" : '';
        $listed = implode(', ', array_map(fn (string $tag, string $what) => "{$tag} ({$what})", array_keys($caravans), $caravans));
        $count = count($caravans);

        return $this->raiseIncident(
            EntryOrderIncidentType::BREED_MISMATCH,
            "En el {$dte->label()}{$where} " . ($count === 1 ? 'llegó 1 caravana' : "llegaron {$count} caravanas")
                . " de una raza que la compra declaró para otra categoría: {$listed}.",
            ['caravans' => array_keys($caravans), 'breeds' => $caravans, 'receipt_sheet' => $sheetLabel, 'other_category' => true],
            $dte->getDteNumber(),
            $userId
        );
    }

    /**
     * Whether the DTE can take this reception. Confirming head needs head in transit on an order
     * that waits for animals. Caravans need head in transit or head received without caravan; on
     * a closed order they can only identify the latter.
     *
     * @throws EntryOrderDomainException
     */
    private function assertReceives(EntryOrderDteEntity $dte, int $caravans, ?int $receivedHeads): void
    {
        $open = $this->status->acceptsReception();
        $uncaravaned = $dte->getUncaravanedHeadCount();

        if (!$open && ($receivedHeads !== null || $uncaravaned === 0)) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()} y no tiene hacienda por recibir.",
                'ORDER_NOT_RECEIVING'
            );
        }

        if (!$open && $caravans > $uncaravaned) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()}: sólo se pueden cargar las caravanas de las {$uncaravaned} cabezas recibidas sin caravana.",
                'CARAVANS_EXCEED_UNCARAVANED',
                'animals'
            );
        }

        $nothing = $receivedHeads !== null ? $dte->pendingCount() === 0 : $dte->toIdentifyCount() === 0;

        if ($nothing) {
            throw EntryOrderDomainException::invalid(
                "El {$dte->label()} no tiene cabezas en tránsito.",
                'DTE_NOTHING_PENDING',
                'dte_id'
            );
        }

        if ($receivedHeads !== null && $caravans > $uncaravaned + $receivedHeads) {
            throw EntryOrderDomainException::invalid(
                "Se cargaron {$caravans} caravanas para {$receivedHeads} cabezas recibidas: no puede haber más caravanas que cabezas.",
                'CARAVANS_EXCEED_HEADS',
                'received_head_count'
            );
        }
    }

    /**
     * Issues the ING-03 receipt sheet of a DTE: a blank line per head still in transit. A DTE has
     * one sheet expected back at a time, so an earlier one still out is replaced. Without a
     * weighing or a reference mode given, the sheet is like the last one of the DTE — or of the
     * order — was; the first one is written in words.
     *
     * @throws EntryOrderDomainException
     */
    public function issueReceiptSheet(
        int $dteId,
        ?int $userId,
        ?WeighingMode $weighingMode = null,
        ?ReferenceMode $referenceMode = null
    ): EntryOrderReceiptSheetEntity {
        $dte = $this->findDte($dteId);

        if (!$dte->isDocumented()) {
            throw EntryOrderDomainException::invalid(
                'Falta el DT-e de este ingreso: cargalo con "Cargar DTE" antes de emitir su hoja de recepción. ' . EntryOrderDteEntity::REQUIRED_MESSAGE,
                'DTE_REQUIRED',
                'dte_id'
            );
        }

        $open = $this->status->acceptsReception() && $dte->toIdentifyCount() > 0;

        if (!$open && $dte->getUncaravanedHeadCount() === 0) {
            throw EntryOrderDomainException::invalid(
                "El {$dte->label()} no tiene cabezas en tránsito ni sin caravana: no hay nada que recibir en planilla.",
                'DTE_NOTHING_PENDING',
                'dte_id'
            );
        }

        $last = $this->lastReceiptSheet($dteId);
        $weighingMode ??= $last?->getWeighingMode() ?? WeighingMode::INDIVIDUAL;
        $referenceMode ??= $last?->getReferenceMode() ?? ReferenceMode::WRITTEN;

        foreach ($this->receiptSheets as $sheet) {
            if ($sheet->getDteId() === $dteId && $sheet->getStatus()->isActive()) {
                $sheet->replace();
            }
        }

        $number = 1 + array_reduce($this->receiptSheets, fn (int $max, EntryOrderReceiptSheetEntity $s) => max($max, $s->getNumber()), 0);
        $sheet = EntryOrderReceiptSheetEntity::issue($number, $dte, $userId, $weighingMode, $referenceMode);
        $this->receiptSheets[] = $sheet;

        return $sheet;
    }

    /**
     * The newest sheet of the DTE, or of the order when the DTE has none: what a new one copies.
     */
    private function lastReceiptSheet(int $dteId): ?EntryOrderReceiptSheetEntity
    {
        $sheets = $this->receiptSheets;
        usort($sheets, fn (EntryOrderReceiptSheetEntity $a, EntryOrderReceiptSheetEntity $b) => $b->getNumber() <=> $a->getNumber());

        foreach ($sheets as $sheet) {
            if ($sheet->getDteId() === $dteId) {
                return $sheet;
            }
        }

        return $sheets[0] ?? null;
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function findReceiptSheet(int $sheetId): EntryOrderReceiptSheetEntity
    {
        foreach ($this->receiptSheets as $sheet) {
            if ($sheet->getId() === $sheetId) {
                return $sheet;
            }
        }

        throw EntryOrderDomainException::invalid("La hoja de recepción no es de la orden {$this->code}.", 'RECEIPT_SHEET_NOT_IN_ORDER', 'receipt_sheet_id');
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function findDte(int $dteId): EntryOrderDteEntity
    {
        foreach ($this->dtes as $dte) {
            if ($dte->getId() === $dteId) {
                return $dte;
            }
        }

        throw EntryOrderDomainException::invalid('El DTE no pertenece a esta orden.', 'DTE_NOT_IN_ORDER', 'dte_id');
    }

    /**
     * The DTE by its number — the one just loaded has no id yet — or null.
     */
    public function findDteByNumber(string $dteNumber): ?EntryOrderDteEntity
    {
        foreach ($this->dtes as $dte) {
            if ($dte->getDteNumber() !== null && strcasecmp($dte->getDteNumber(), $dteNumber) === 0) {
                return $dte;
            }
        }

        return null;
    }

    /**
     * No more will come. From AWAITING_DTE once some DTE was loaded (the seller will not send the
     * rest), or from IN_TRANSIT: the head of each DTE still in transit are declared missing, with
     * an incident. Without any DTE the order is cancelled instead.
     *
     * @throws EntryOrderDomainException
     */
    public function closeIncomplete(string $reason, ?int $userId = null): void
    {
        $allowed = ($this->status === EntryOrderStatus::AWAITING_DTE && $this->dtes !== [])
            || $this->status === EntryOrderStatus::IN_TRANSIT;

        if (!$allowed) {
            throw EntryOrderDomainException::invalidStateTransition($this->status->label(), EntryOrderStatus::CLOSED_INCOMPLETE->label());
        }

        if (trim($reason) === '') {
            throw EntryOrderDomainException::reasonRequired('cerrar incompleta');
        }

        foreach ($this->dtes as $dte) {
            if ($dte->pendingCount() > 0) {
                $this->declareMissing($dte, $dte->pendingCount(), trim($reason), $userId);
            }
        }

        // Head bought that never came on any DTE are also something to settle with the seller.
        $withoutDte = $this->undeclaredCount();

        if ($withoutDte > 0) {
            $words = $withoutDte === 1 ? 'cabeza nunca tuvo' : 'cabezas nunca tuvieron';

            $this->raiseIncident(
                EntryOrderIncidentType::MISSING_DTE,
                "Orden por {$this->troop->headCount} cabezas; {$withoutDte} {$words} DTE. Motivo: " . trim($reason),
                ['declared' => $this->troop->headCount, 'with_dte' => $this->withDteCount(), 'missing_dte' => $withoutDte, 'reason' => trim($reason)],
                null,
                $userId
            );
        }

        // Closed incomplete once the head received without caravan are identified, if any.
        $this->closingReason = trim($reason);
        $this->finish();
    }

    /**
     * The purchase did not happen. Never once a DTE was loaded: the order is closed incomplete
     * instead. A draft is discarded without a reason; a confirmed order needs one.
     *
     * @throws EntryOrderDomainException
     */
    public function cancel(?string $reason): void
    {
        $allowed = $this->status === EntryOrderStatus::DRAFT
            || ($this->status === EntryOrderStatus::AWAITING_DTE && $this->dtes === []);

        if (!$allowed) {
            throw EntryOrderDomainException::invalidStateTransition($this->status->label(), EntryOrderStatus::CANCELLED->label());
        }

        $reason = trim((string) $reason);

        if ($this->status === EntryOrderStatus::AWAITING_DTE && $reason === '') {
            throw EntryOrderDomainException::reasonRequired('anular');
        }

        $this->status = EntryOrderStatus::CANCELLED;
        $this->closingReason = $reason !== '' ? $reason : null;
        $this->closedAt = new DateTimeImmutable();
    }

    /**
     * Writes down what was agreed with the provider. Neither the status nor anything else changes.
     *
     * @throws EntryOrderDomainException
     */
    public function resolveIncident(int $incidentId, string $resolution, ?int $userId): EntryOrderIncidentEntity
    {
        foreach ($this->incidents as $incident) {
            if ($incident->getId() === $incidentId) {
                $incident->resolve($resolution, $userId);

                return $incident;
            }
        }

        throw EntryOrderDomainException::invalid('La novedad no pertenece a esta orden.', 'INCIDENT_NOT_FOUND');
    }

    /**
     * Stamps the paper. A draft is not printed: the sheet is the record of a closed purchase.
     *
     * @throws EntryOrderDomainException
     */
    public function markPrinted(): void
    {
        if ($this->status === EntryOrderStatus::DRAFT) {
            throw EntryOrderDomainException::invalid(
                'Un borrador no se imprime: confirmá la compra primero.',
                'DRAFT_NOT_PRINTABLE'
            );
        }

        if ($this->printedAt === null) {
            $this->printedAt = new DateTimeImmutable();
        }
    }

    /**
     * Head declared by the DTEs with their paper. May exceed the head bought: a DTE with head in
     * excess is loaded anyway.
     */
    public function withDteCount(): int
    {
        return $this->declaredCount() - $this->withoutDteHeadCount();
    }

    /**
     * Head bought still waiting for their document, moving already or not.
     */
    public function pendingDteCount(): int
    {
        return max(0, (int) $this->troop->headCount - $this->withDteCount());
    }

    /**
     * Head declared on the order, with their paper or without it.
     */
    public function declaredCount(): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->getHeadCount(), $this->dtes));
    }

    /**
     * Head bought that nothing declares yet: neither a DTE nor head moving without it.
     */
    public function undeclaredCount(): int
    {
        return max(0, (int) $this->troop->headCount - $this->declaredCount());
    }

    /**
     * Head moving with their paper still to come.
     */
    public function withoutDteHeadCount(): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->isDocumented() ? 0 : $d->getHeadCount(), $this->dtes));
    }

    /**
     * Some head moved without their paper: a reminder, never a block ("Sin DTE").
     */
    public function isWithoutDte(): bool
    {
        return $this->withoutDteHeadCount() > 0;
    }

    /**
     * How many papers were loaded.
     */
    public function documentedDteCount(): int
    {
        return count(array_filter($this->dtes, fn (EntryOrderDteEntity $d) => $d->isDocumented()));
    }

    /**
     * Head of the DTEs still on their way.
     */
    public function inTransitCount(): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->pendingCount(), $this->dtes));
    }

    public function receivedCount(): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->receivedCount(), $this->dtes));
    }

    /**
     * Head received whose caravan is still to write.
     */
    public function uncaravanedCount(): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->getUncaravanedHeadCount(), $this->dtes));
    }

    /**
     * Caravans received of a sex: only meaningful when the caravans were loaded (the detail).
     */
    public function receivedCountBySex(string $sex): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->receivedCountBySex($sex), $this->dtes));
    }

    /**
     * Caravans received on a category line: only meaningful when the caravans were loaded (the detail).
     */
    public function receivedCountByCategory(int $position): int
    {
        $count = 0;

        foreach ($this->dtes as $dte) {
            foreach ($dte->getAnimals() as $animal) {
                $count += $animal->getCategoryPosition() === $position ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * Caravans received of a breed line: only meaningful when the caravans were loaded (the detail).
     */
    /** Caravans received of a breed and a sex (M, H). */
    public function receivedCountByBreedAndSex(int $position, string $sex): int
    {
        $count = 0;

        foreach ($this->dtes as $dte) {
            foreach ($dte->getAnimals() as $animal) {
                $count += $animal->getBreedPosition() === $position && $animal->getSex() === $sex ? 1 : 0;
            }
        }

        return $count;
    }

    public function receivedCountByBreed(int $position): int
    {
        $count = 0;

        foreach ($this->dtes as $dte) {
            foreach ($dte->getAnimals() as $animal) {
                $count += $animal->getBreedPosition() === $position ? 1 : 0;
            }
        }

        return $count;
    }

    public function missingCount(): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->getMissingHeadCount(), $this->dtes));
    }

    /**
     * Head received without caravan and written off before getting one.
     */
    public function writtenOffCount(): int
    {
        return array_sum(array_map(fn (EntryOrderDteEntity $d) => $d->getWrittenOffHeadCount(), $this->dtes));
    }

    /**
     * Head pending identification by batch, over all its DTEs.
     *
     * @return array<int, int>
     */
    public function pendingByBatch(): array
    {
        $byBatch = [];

        foreach ($this->dtes as $dte) {
            foreach ($dte->getPendingByBatch() as $batchId => $count) {
                $byBatch[$batchId] = ($byBatch[$batchId] ?? 0) + $count;
            }
        }

        return $byBatch;
    }

    public function openIncidentsCount(): int
    {
        return count(array_filter($this->incidents, fn (EntryOrderIncidentEntity $i) => $i->isOpen()));
    }

    /**
     * The DTEs not yet stored: the one being loaded now.
     *
     * @return EntryOrderDteEntity[]
     */
    public function unsavedDtes(): array
    {
        return array_values(array_filter($this->dtes, fn (EntryOrderDteEntity $d) => $d->getId() === null));
    }

    /**
     * Stored DTEs whose declared or missing head changed in this operation.
     *
     * @return EntryOrderDteEntity[]
     */
    public function changedDtes(): array
    {
        return array_values(array_filter($this->dtes, fn (EntryOrderDteEntity $d) => $d->getId() !== null && $d->isChanged()));
    }

    /**
     * Caravans of a reception that entered another batch than the plan in force said: one deviation
     * per planned and actual batch. Never blocks; the planner reviews it.
     *
     * @param list<string> $caravans
     */
    public function recordDestinationDeviation(
        ?int $plannedBatchId,
        string $planned,
        ?int $actualBatchId,
        string $actual,
        array $caravans,
        int $headCount,
        ?string $reason,
        ?string $dteNumber,
        ?int $userId
    ): EntryOrderDeviationEntity {
        $deviation = EntryOrderDeviationEntity::record(
            EntryOrderDeviationKind::DESTINATION,
            $planned,
            $actual,
            $plannedBatchId,
            $actualBatchId,
            $headCount,
            ['caravans' => $caravans],
            $reason,
            $dteNumber,
            $userId
        );
        $this->deviations[] = $deviation;

        return $deviation;
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function reviewDeviation(int $deviationId, ?string $note, ?int $userId): EntryOrderDeviationEntity
    {
        foreach ($this->deviations as $deviation) {
            if ($deviation->getId() === $deviationId) {
                $deviation->review($note, $userId);

                return $deviation;
            }
        }

        throw EntryOrderDomainException::invalid('El desvío no pertenece a esta orden.', 'DEVIATION_NOT_FOUND');
    }

    /**
     * @return EntryOrderDeviationEntity[]
     */
    public function getDeviations(): array
    {
        return $this->deviations;
    }

    /**
     * @return EntryOrderDeviationEntity[]
     */
    public function unsavedDeviations(): array
    {
        return array_values(array_filter($this->deviations, fn (EntryOrderDeviationEntity $d) => $d->getId() === null));
    }

    /**
     * @return EntryOrderDeviationEntity[]
     */
    public function reviewedDeviations(): array
    {
        return array_values(array_filter($this->deviations, fn (EntryOrderDeviationEntity $d) => $d->getId() !== null && $d->isReviewedNow()));
    }

    /**
     * A plan in words: "Vaquillona · Angus → Rodeo Cría Norte; Ternero → Destete", or what is left
     * to the transit batch. `$batchNames` names the batches of rules that do not carry it yet.
     *
     * @param array<int, string> $batchNames
     */
    public function planLabel(EntryDestinationPlan $plan, array $batchNames = []): string
    {
        if ($plan->isEmpty()) {
            return 'Sin destino: lote de tránsito';
        }

        return implode('; ', array_map(
            fn (EntryOrderDestinationEntity $r) => EntryDestinationPlan::labelOf($r, $this->troop) . ' → ' . ($r->getBatchName() ?? $batchNames[$r->getBatchId()] ?? "Lote #{$r->getBatchId()}"),
            $plan->rules()
        ));
    }

    /**
     * @return list<array{category_position: int, breed_position: ?int, sex_scope: string, batch_id: int}>
     */
    private static function rulesOf(EntryDestinationPlan $plan): array
    {
        return array_map(fn (EntryOrderDestinationEntity $r) => [
            'category_position' => $r->getCategoryPosition(),
            'breed_position' => $r->getBreedPosition(),
            'sex_scope' => $r->getSexScope()->value,
            'batch_id' => $r->getBatchId(),
        ], $plan->rules());
    }

    /**
     * @return EntryOrderIncidentEntity[]
     */
    public function unsavedIncidents(): array
    {
        return array_values(array_filter($this->incidents, fn (EntryOrderIncidentEntity $i) => $i->getId() === null));
    }

    /**
     * @return EntryOrderIncidentEntity[]
     */
    public function resolvedIncidents(): array
    {
        return array_values(array_filter($this->incidents, fn (EntryOrderIncidentEntity $i) => $i->getId() !== null && $i->isResolvedNow()));
    }

    public function isTroopReplaced(): bool
    {
        return $this->troopReplaced;
    }

    public function getDestinations(): EntryDestinationPlan
    {
        return $this->destinations;
    }

    /**
     * Its destinations were declared or changed in this operation: they are stored whole again.
     */
    public function isDestinationsReplaced(): bool
    {
        return $this->destinationsReplaced;
    }

    /**
     * What the order is waiting for: first the documents, then the animals. Called after a DTE is
     * loaded or corrected and after every reception.
     */
    private function refreshStatus(): void
    {
        if ($this->status->awaitsIdentification()) {
            $this->finish();

            return;
        }

        if (!$this->status->acceptsReception()) {
            return;
        }

        if ($this->undeclaredCount() > 0) {
            $this->status = EntryOrderStatus::AWAITING_DTE;   // waiting for documents

            return;
        }

        if ($this->inTransitCount() > 0) {
            $this->status = EntryOrderStatus::IN_TRANSIT;     // waiting for the animals

            return;
        }

        $this->finish();
    }

    /**
     * Nothing more arrives. While some head received have no caravan the order waits for them
     * (RECEIVED): it is not finished until every animal is in the system. Then it closes: complete,
     * or incomplete when head did not arrive or it was closed by hand (its reason kept).
     */
    private function finish(): void
    {
        if ($this->uncaravanedCount() > 0) {
            $this->status = EntryOrderStatus::RECEIVED;       // waiting for the caravans

            return;
        }

        if ($this->missingCount() > 0 || $this->writtenOffCount() > 0 || $this->closingReason !== null) {
            $this->status = EntryOrderStatus::CLOSED_INCOMPLETE;
            $this->closingReason ??= $this->missingSummary();
        } else {
            $this->status = EntryOrderStatus::COMPLETED;
        }

        $this->closedAt ??= new DateTimeImmutable();
    }

    /**
     * Why an order closed by itself: what did not arrive and why, so it reads at the top of the
     * order without opening the incidents. "2 cabezas no llegaron. Motivo: murieron en el viaje".
     */
    private function missingSummary(): string
    {
        $count = $this->missingCount();
        $writtenOff = $this->writtenOffCount();
        $reasons = [];
        $types = [EntryOrderIncidentType::MISSING_HEAD, EntryOrderIncidentType::HEAD_WRITTEN_OFF];

        foreach ($this->incidents as $incident) {
            $reason = in_array($incident->getType(), $types, true) ? ($incident->getMetadata()['reason'] ?? null) : null;

            if (is_string($reason) && trim($reason) !== '') {
                $reasons[trim($reason)] = true;
            }
        }

        $what = array_values(array_filter([
            $count > 0 ? ($count === 1 ? '1 cabeza no llegó' : "{$count} cabezas no llegaron") : null,
            $writtenOff > 0 ? ($writtenOff === 1 ? '1 cabeza se dio de baja sin caravana' : "{$writtenOff} cabezas se dieron de baja sin caravana") : null,
        ]));
        $what = ucfirst(implode('; ', $what));
        $why = array_keys($reasons);

        return $why === [] ? "{$what}." : "{$what}. Motivo: " . implode('; ', $why);
    }

    private function declareMissing(EntryOrderDteEntity $dte, int $head, string $reason, ?int $userId): EntryOrderIncidentEntity
    {
        $dte->declareMissing($head);
        $words = $head === 1 ? 'cabeza' : 'cabezas';
        $verb = $head === 1 ? 'no llegará' : 'no llegarán';

        return $this->raiseIncident(
            EntryOrderIncidentType::MISSING_HEAD,
            "{$head} {$words} del {$dte->label()} {$verb}. Motivo: {$reason}",
            ['count' => $head, 'reason' => $reason],
            $dte->getDteNumber(),
            $userId
        );
    }

    /**
     * The head the DTEs declare over the head bought, raised once for what this change added.
     *
     * @return EntryOrderIncidentEntity[]
     */
    private function raiseHeadExcess(int $before, ?string $dteNumber, string $how, ?int $userId, ?string $reason = null): array
    {
        $raised = [];
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        foreach (self::excessOf((int) $this->troop->headCount, $before, $this->declaredCount()) as $excess) {
            $raised[] = $this->raiseIncident(
                EntryOrderIncidentType::EXCESS_HEAD,
                self::withReason("Orden por {$this->troop->headCount} cabezas; {$how} suman {$this->declaredCount()} (+{$excess}).", $reason),
                ['declared' => $this->troop->headCount, 'with_dte' => $this->declaredCount(), 'excess' => $excess, 'reason' => $reason],
                $dteNumber,
                $userId
            );
        }

        return $raised;
    }

    /** An incident's text with the reason someone gave for the difference, when there is one. */
    private static function withReason(string $detail, ?string $reason): string
    {
        $reason = $reason !== null ? trim($reason) : '';

        return $reason !== '' ? "{$detail} Motivo: {$reason}" : $detail;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function raiseIncident(EntryOrderIncidentType $type, string $detail, array $metadata, ?string $dteNumber, ?int $userId): EntryOrderIncidentEntity
    {
        $incident = EntryOrderIncidentEntity::raise($type, $detail, $metadata, $dteNumber, $userId);
        $this->incidents[] = $incident;

        return $incident;
    }

    /**
     * Whether an open head-count incident no longer shows the difference it was raised for: a
     * correction left the DTE and the purchase in agreement, or a later one of the same kind (on
     * the same DTE, for an arrival) replaced its figures. It stays open for the person to settle
     * with the provider, but the screen says so instead of repeating the old figures.
     */
    public function incidentNoLongerDiffers(EntryOrderIncidentEntity $incident): bool
    {
        if (!$incident->isOpen() || $incident->getId() === null) {
            return false;
        }

        $superseded = array_filter($this->incidents, fn (EntryOrderIncidentEntity $later) => $later->getId() !== null
            && $later->getId() > $incident->getId()
            && $later->getType() === $incident->getType()
            && ($incident->getType() !== EntryOrderIncidentType::ARRIVAL_EXCESS
                || ($later->getDteId() ?? $later->getDteNumber()) === ($incident->getDteId() ?? $incident->getDteNumber())));

        if ($superseded !== []) {
            return in_array($incident->getType(), [EntryOrderIncidentType::ARRIVAL_EXCESS, EntryOrderIncidentType::EXCESS_HEAD], true);
        }

        return match ($incident->getType()) {
            EntryOrderIncidentType::ARRIVAL_EXCESS => array_filter(
                $this->dtes,
                fn (EntryOrderDteEntity $dte) => self::sameDte($incident, $dte) && $dte->excessCount() === 0
            ) !== [],
            EntryOrderIncidentType::EXCESS_HEAD => $this->declaredCount() <= (int) $this->troop->headCount,
            default => false,
        };
    }

    private static function sameDte(EntryOrderIncidentEntity $incident, EntryOrderDteEntity $dte): bool
    {
        return ($incident->getDteId() !== null && $incident->getDteId() === $dte->getId())
            || ($incident->getDteNumber() !== null && $dte->getDteNumber() !== null && strcasecmp($incident->getDteNumber(), $dte->getDteNumber()) === 0);
    }

    /**
     * The excess a change added over what was declared, as a one-element list, or none.
     *
     * @return list<int>
     */
    private static function excessOf(int $declared, int $before, int $after): array
    {
        $excess = $after - max($declared, $before);

        return $after > $declared && $excess > 0 ? [$excess] : [];
    }

    /**
     * Null while a draft has no name yet: it is demanded when the purchase is confirmed.
     */
    private static function cleanBatchName(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', (string) $name));

        return $name !== '' ? $name : null;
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

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getStatus(): EntryOrderStatus
    {
        return $this->status;
    }

    public function getKind(): TransferOrderKind
    {
        return $this->kind;
    }

    public function getTroop(): EntryTroop
    {
        return $this->troop;
    }

    public function getBatchName(): ?string
    {
        return $this->batchName;
    }

    public function getBatchNameMode(): BatchNameMode
    {
        return $this->batchNameMode;
    }

    public function getBatchId(): ?int
    {
        return $this->batchId;
    }

    public function getRequestedByUserId(): ?int
    {
        return $this->requestedByUserId;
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

    /** Only confirmed, still-open orders may be communicated to field staff via WhatsApp. */
    public function canShareWhatsApp(): bool
    {
        return $this->status->isOpen() && !$this->status->isEditable();
    }

    /**
     * Assigns or unassigns the responsible staff member on any open order (including drafts and
     * in-progress orders) and syncs the text snapshot so printed sheets stay aligned.
     *
     * @throws EntryOrderDomainException
     */
    public function assign(?int $employeeId, ?string $responsableSnapshot): void
    {
        if (!$this->status->isOpen()) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()}: no se puede cambiar el responsable.",
                'ORDER_NOT_OPEN'
            );
        }

        $this->employeeId = $employeeId;
        $this->troop = $this->troop->withResponsable($responsableSnapshot);
    }

    /** Records which staff member completed/closed the order in the field. */
    public function recordCompletedBy(?int $employeeId): void
    {
        $this->completedByEmployeeId = $employeeId;
    }

    /**
     * Records that this firm order was communicated via WhatsApp to the given employee.
     *
     * @throws EntryOrderDomainException
     */
    public function recordWhatsAppNotification(int $employeeId, ?DateTimeInterface $at = null): void
    {
        if (!$this->canShareWhatsApp()) {
            throw EntryOrderDomainException::invalid(
                "La orden {$this->code} está {$this->status->label()}: sólo se comunican órdenes confirmadas abiertas.",
                'ORDER_NOT_COMMUNICABLE'
            );
        }

        $this->notifiedEmployeeId = $employeeId;
        $this->notifiedAt = $at ?? new DateTimeImmutable();
    }

    public function getConfirmedAt(): ?DateTimeInterface
    {
        return $this->confirmedAt;
    }

    public function getPrintedAt(): ?DateTimeInterface
    {
        return $this->printedAt;
    }

    public function getFirstDteAt(): ?DateTimeInterface
    {
        return $this->firstDteAt;
    }

    public function getClosedAt(): ?DateTimeInterface
    {
        return $this->closedAt;
    }

    public function getClosingReason(): ?string
    {
        return $this->closingReason;
    }

    /**
     * @return EntryOrderDteEntity[]
     */
    public function getDtes(): array
    {
        return $this->dtes;
    }

    /**
     * @return EntryOrderIncidentEntity[]
     */
    public function getIncidents(): array
    {
        return $this->incidents;
    }

    /**
     * @return EntryOrderReceiptSheetEntity[]
     */
    public function getReceiptSheets(): array
    {
        return $this->receiptSheets;
    }

    /**
     * @return EntryOrderReceiptSheetEntity[]
     */
    public function unsavedReceiptSheets(): array
    {
        return array_values(array_filter($this->receiptSheets, fn (EntryOrderReceiptSheetEntity $s) => $s->getId() === null));
    }

    /**
     * @return EntryOrderReceiptSheetEntity[]
     */
    public function changedReceiptSheets(): array
    {
        return array_values(array_filter($this->receiptSheets, fn (EntryOrderReceiptSheetEntity $s) => $s->getId() !== null && $s->isChanged()));
    }

    /**
     * @return TransferOrderHistoryEntity[]
     */
    public function getHistory(): array
    {
        return $this->history;
    }

    public function getCreatedAt(): ?DateTimeInterface
    {
        return $this->createdAt;
    }

    /**
     * Display name of something the order points to: provider, farm, farm_renspa, batch,
     * requested_by.
     */
    public function name(string $key): ?string
    {
        return $this->names[$key] ?? null;
    }
}
