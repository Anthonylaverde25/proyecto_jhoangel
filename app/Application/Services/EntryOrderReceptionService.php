<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\EntryOrders\ReceiveDTO;
use App\Core\Entities\BatchEntity;
use App\Core\Entities\EntryOrderAnimalEntity;
use App\Core\Entities\EntryOrderBreedEntity;
use App\Core\Entities\EntryOrderCategoryEntity;
use App\Core\Entities\EntryOrderDteEntity;
use App\Core\Entities\EntryOrderEntity;
use App\Core\Entities\EntryOrderReceiptSheetEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\EntryOrderIncidentType;
use App\Core\Enums\ReceiptSheetStatus;
use App\Core\Enums\WeighingMethod;
use App\Core\Enums\WeighingMode;
use App\Core\Enums\WeighingSource;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Exceptions\EntryDteValidationException;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBreedRepository;
use App\Core\Services\BatchWeightService;
use App\Core\Services\CaravanWeighingRecorder;
use App\Core\ValueObjects\WeighingReading;
use App\Core\Services\TroopLineResolver;
use App\Core\ValueObjects\CaravanProvenance;
use App\Core\ValueObjects\EntryDestinationPlan;
use App\Core\ValueObjects\EntryTroop;
use App\Core\ValueObjects\TroopLineMatch;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanBodyCondition;
use App\Models\CaravanMovement;
use App\Models\Farm;
use Carbon\CarbonImmutable;

/**
 * The animals of a DTE of an entry order arrived. Each line is a caravan written down at the
 * chute — on an ING-03 sheet or by hand — and receiving it creates it: in the order's batch, with
 * the order's provenance, its entry date (and weight and body condition, if taken) and its PURCHASE
 * movement. Sex and breed are the order's unless the order has both sexes or several breeds, and
 * then each line says which. A manual reception confirms the head that arrived and closes the DTE;
 * its caravans are optional and can be written later, identifying head already received. The category is the only one of the order the animal's sex admits;
 * when its sex admits several, the line says which (CAT, the category's number). Head of the DTE left out stay in transit, unless they are declared as
 * never arriving. More animals than the DTE declares are received anyway and raised as an incident.
 * A sheet printed with words brings breed, coat and category as written: TroopLineResolver turns
 * them into the order's lines, and a breed of the catalog the order does not declare is received
 * with that breed and raised as an incident. What the chute saw on an animal as it came off the
 * truck (an injured eye, ear or limb) is kept on its reception line.
 * A sheet weighed with one average records that weight on each caravan as an average, not as a
 * weighing of the animal; so does a line marked `weight_is_average` (its category's average,
 * given on screen).
 *
 * Each caravan goes to the batch its line and sex are sent to (the order's destinations, which the
 * reception itself may decide), or — distributed by animal at the chute — to the batch its line
 * names; else to the order's transit batch, created by the first reception that needs it. One that enters an own batch directly takes that farm's RENSPA, keeps the
 * seller's in its provenance and has a single PURCHASE movement. Head confirmed by count are pending
 * in the batches they went to; a caravan written later for one of them enters with the day it
 * arrived, not the day it was written.
 *
 * Everything is checked before anything is written, and every problem is reported at once, by row.
 * Must run inside the transaction that saves the order, and `settleBatch()` must follow the save.
 */
final class EntryOrderReceptionService
{
    public function __construct(
        private readonly BatchWeightService $batchWeightService,
        private readonly IBreedRepository $breedRepository,
        private readonly EntryOrderDestinationValidator $destinationValidator,
        private readonly CaravanWeighingRecorder $weighingRecorder,
        private readonly EntryOrderFactory $orderFactory,
        private readonly BatchEntryGuard $entryGuard,
        private readonly IAnimalCategoryRepository $categoryRepository
    ) {
    }

    /**
     * @return array{warnings: list<array{code: string, message: string, row?: int}>, metadata: array<string, mixed>}
     *
     * @throws EntryDteValidationException
     * @throws EntryOrderDomainException
     */
    public function receive(EntryOrderEntity $order, ReceiveDTO $dto, ?int $userId): array
    {
        // The plan in force when the animals arrive: what a deviation is measured against.
        $planBefore = $order->getDestinations();
        $redistributed = $this->decideDestinations($order, $dto, $userId);
        // What has no destination goes to the transit batch: the first reception that needs it creates
        // it — also one that sends animals there by its own choice.
        // Distributed by animal, only what the reception itself sends there needs it.
        $byAnimal = $dto->namedBatchIds() !== [] || $dto->wantsTransit();
        $transitWarnings = match (true) {
            $dto->wantsTransit() => $this->orderFactory->createTransitBatch($order),
            $byAnimal => [],
            default => $this->orderFactory->attachTransitBatchIfNeeded($order),
        };
        $dto = $dto->withTransitBatch($order->getBatchId());

        // Distributed by animal: the own batches it names are checked like any destination.
        $named = array_values(array_diff($dto->namedBatchIds(), [(int) $order->getBatchId()]));
        $this->destinationValidator->assertUsable($named);
        $receptionBatchIds = $dto->wantsTransit() && $order->getBatchId() !== null ? [...$named, $order->getBatchId()] : $named;

        ['dte' => $dte, 'sheet' => $sheet, 'warnings' => $warnings, 'rows' => $rows] = $this->validate($order, $dto, $receptionBatchIds);
        $warnings = [...$transitWarnings, ...$warnings];

        // Caravans of head already received by count: their batch was decided then.
        $identifying = $dto->receivedHeadCount === null && $dte->getHeadsReceivedAt() !== null;
        $origin = $this->origin($order, $dte);
        $targets = $this->targets($order, $rows, $warnings);
        $dates = $this->entryDates($dte, $dto, $targets);
        $animals = [];
        $otherBreed = [];
        $crossBreed = [];
        foreach ($rows as $i => $row) {
            $animals[] = $this->enter($order, $dte, $row, $origin, $dto, $userId, $sheet, $targets[$i], $dates[$i]);

            if ($row['other_breed'] !== null) {
                $otherBreed[$row['caravana']] = $row['other_breed']['label'];
            }

            if (($row['cross_breed'] ?? null) !== null) {
                $crossBreed[$row['caravana']] = $row['cross_breed'];
            }
        }

        $incidents = $order->receive(
            $dte,
            $animals,
            $dto->missingHeadCount,
            $dto->reason,
            $userId,
            $sheet?->label(),
            $dto->receivedHeadCount,
            array_map(fn (array $t) => $t['batch_id'], $targets),
            $dto->headsByBatch,
            $dto->receivedAt,
            $receptionBatchIds
        );

        $deviations = $this->recordDeviations($order, $planBefore, $dto, $rows, $targets, $dte, $identifying, $userId);
        foreach ($deviations as $said) {
            $warnings[] = ['code' => 'DESTINATION_DEVIATION', 'message' => "Desvío del plan: {$said}. Queda registrado para revisar."];
        }

        foreach ($order->pendingCorrections() as $correction) {
            $warnings[] = [
                'code' => 'PENDING_SPLIT_CORRECTED',
                'message' => 'Una caravana ' . self::ofBatch($this->batchLabel($correction['batch_id'], $targets)) . " identificó una cabeza que se había anotado en otro lote "
                    . "({$correction['dte_label']}): el reparto declarado al recibir no era exacto y se corrigió.",
            ];
        }
        $sheet?->process($dto->pages !== [] ? $dto->pages : range(1, $sheet->getPageCount()));

        if ($otherBreed !== []) {
            $incidents[] = $order->reportBreedMismatch($dte, $otherBreed, $sheet?->label(), $userId);
        }

        if ($crossBreed !== []) {
            $incidents[] = $order->reportBreedOfOtherCategory($dte, $crossBreed, $sheet?->label(), $userId);
        }

        foreach ($incidents as $incident) {
            // Missing head are what the reviewer declared; another breed was already said line by line.
            if (!in_array($incident->getType(), [EntryOrderIncidentType::MISSING_HEAD, EntryOrderIncidentType::BREED_MISMATCH], true)) {
                $warnings[] = [
                    'code' => $incident->getType()->value,
                    'message' => $incident->getDetail() . ' Se registró una novedad para revisar con el proveedor.',
                ];
            }
        }

        // What entered each batch on each day: the curve adds it to the picture of that day.
        $arrivals = [];
        foreach ($rows as $i => $row) {
            $key = $targets[$i]['batch_id'] . '|' . $dates[$i];
            $arrivals[$key] ??= ['batch_id' => $targets[$i]['batch_id'], 'date' => $dates[$i], 'caravans' => 0, 'weighed' => 0, 'total_weight' => 0.0];
            $arrivals[$key]['caravans']++;
            if ($row['weight'] !== null) {
                $arrivals[$key]['weighed']++;
                $arrivals[$key]['total_weight'] += (float) $row['weight'];
            }
        }

        return [
            'warnings' => $warnings,
            'metadata' => [
                'reception' => true,
                'destinations_changed' => $redistributed,
                // "3 cab. a Vaquillonas 1er Servicio en lugar de Rodeo Cría Norte": the history says it.
                'deviations' => $deviations,
                'identifying' => $identifying,
                'transit_batch_id' => $order->getBatchId(),
                // Caravans created in each batch, by entry day: the ones whose weight is recalculated.
                'batches' => array_values($arrivals),
                'pending_by_batch' => $dte->getPendingByBatch(),
                'method' => $dto->method->value,
                'dte_number' => $dte->getDteNumber(),
                'received_at' => $dto->receivedAt,
                'received' => $dto->receivedHeadCount ?? count($animals),
                'received_head_count' => $dto->receivedHeadCount,
                'caravans' => count($animals),
                'missing' => $dto->missingHeadCount,
                'reason' => $dto->reason,
                'in_transit' => $order->inTransitCount(),
                'incidents' => array_map(fn ($i) => $i->getType()->value, $incidents),
                'receipt_sheet' => $sheet?->label(),
                'tri_number' => $dto->triNumber,
                'pages' => $sheet !== null ? $dto->pages : null,
                'arrival_findings' => self::findingCounts($animals),
            ],
        ];
    }

    /**
     * Where the animals go, when the reception decides it: it becomes the order's distribution from
     * now on, as "Editar distribución" does. What was received before stays where it is.
     *
     * @throws EntryOrderDomainException
     */
    private function decideDestinations(EntryOrderEntity $order, ReceiveDTO $dto, ?int $userId): bool
    {
        if ($dto->destinations === null || $dto->destinations->equals($order->getDestinations())) {
            return false;
        }

        $batches = $this->destinationValidator->assertUsable($dto->destinations->batchIds());
        $order->redistribute(
            $dto->destinations,
            null,
            $dto->destinationReason,
            $userId,
            batchNames: array_map(fn ($batch) => (string) $batch->getName(), $batches)
        );

        return true;
    }

    /**
     * What this reception did differently from the plan in force when the animals arrived: the
     * caravans whose plan named an own batch and entered another one, by planned and actual batch.
     * Counting head without caravans, only a plan of one batch for the whole troop can be compared.
     * Identifying head already received is not a decision: their batch was chosen when counted.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array{batch_id: int, own: bool, renspa: ?string, name: ?string}> $targets
     * @return list<string> the deviations in words, for the history
     */
    private function recordDeviations(
        EntryOrderEntity $order,
        EntryDestinationPlan $plan,
        ReceiveDTO $dto,
        array $rows,
        array $targets,
        EntryOrderDteEntity $dte,
        bool $identifying,
        ?int $userId
    ): array {
        if ($plan->isEmpty() || $identifying) {
            return [];
        }

        $troop = $order->getTroop();
        $groups = [];

        foreach ($rows as $i => $row) {
            $sex = AnimalSex::from($troop->sexComposition?->inheritedSex()?->value ?? (string) $row['sex']);
            $line = self::categoryOf($troop, $row['category_position'], $sex);
            $planned = $line !== null ? $plan->batchFor($line->getPosition(), $row['breed_position'] ?? null, $sex) : null;
            $actual = $targets[$i]['batch_id'];

            if ($planned !== null && $planned !== $actual) {
                $groups["{$planned}|{$actual}"] ??= ['planned' => $planned, 'actual' => $actual, 'caravans' => [], 'head' => 0];
                $groups["{$planned}|{$actual}"]['caravans'][] = (string) $row['caravana'];
                $groups["{$planned}|{$actual}"]['head']++;
            }
        }

        // By count, as declared by who received them: what went elsewhere than a plan of several batches.
        if ($rows === [] && $dto->receivedHeadCount !== null && $dto->declaredDeviations !== []) {
            foreach ($dto->declaredDeviations as $declared) {
                $this->assertDeclaredDeviation($declared, $plan, $dto, $order);
                $key = "{$declared['planned']}|{$declared['actual']}";
                $groups[$key] ??= ['planned' => $declared['planned'], 'actual' => $declared['actual'], 'caravans' => [], 'head' => 0];
                $groups[$key]['head'] += $declared['head'];
            }
        } elseif ($rows === [] && $dto->receivedHeadCount !== null && count($plan->batchIds()) === 1 && $plan->coversAll($troop)) {
            // By count: only a plan of one batch for everything says where each head should have gone.
            $planned = $plan->batchIds()[0];

            // The transit batch's head already come under its id (ReceiveDTO::withTransitBatch).
            foreach ($dto->headsByBatch as $batchId => $head) {
                $actual = (int) $batchId;

                if ($actual > 0 && $actual !== $planned && $head > 0) {
                    $groups["{$planned}|{$actual}"] = ['planned' => $planned, 'actual' => $actual, 'caravans' => [], 'head' => (int) $head];
                }
            }
        }

        $said = [];

        foreach ($groups as $group) {
            $plannedName = $this->planBatchName($plan, $group['planned']);
            $actualName = $group['actual'] === $order->getBatchId()
                ? ((string) $order->getBatchName()) . ' (tránsito)'
                : $this->targetName($group['actual'], $targets, $dte);
            $order->recordDestinationDeviation(
                $group['planned'],
                $plannedName,
                $group['actual'],
                $actualName,
                $group['caravans'],
                $group['head'],
                $dto->destinationReason,
                $dte->getDteNumber(),
                $userId
            );
            $said[] = "{$group['head']} cab. a {$actualName} en lugar de {$plannedName}";
        }

        return $said;
    }

    /**
     * A deviation declared at a reception by count: from a batch of the plan to a batch this
     * reception counted head into, with no more head than went there.
     *
     * @param array{planned: int, actual: int, head: int} $declared
     *
     * @throws EntryOrderDomainException
     */
    private function assertDeclaredDeviation(array $declared, EntryDestinationPlan $plan, ReceiveDTO $dto, EntryOrderEntity $order): void
    {
        if (!in_array($declared['planned'], $plan->batchIds(), true)) {
            throw EntryOrderDomainException::invalid('El desvío declarado parte de un lote que no está en el plan de la orden.', 'DEVIATION_PLANNED_UNKNOWN', 'declared_deviations');
        }

        if ($declared['planned'] === $declared['actual']) {
            throw EntryOrderDomainException::invalid('El desvío declarado va al mismo lote que el plan.', 'DEVIATION_SAME_BATCH', 'declared_deviations');
        }

        $counted = (int) ($dto->headsByBatch[$declared['actual']] ?? 0);

        if ($declared['head'] > $counted) {
            $where = $declared['actual'] === $order->getBatchId() ? 'al tránsito' : 'a ese lote';
            throw EntryOrderDomainException::invalid(
                "El desvío declara {$declared['head']} cabezas, pero {$where} fueron {$counted}.",
                'DEVIATION_EXCEEDS_SPLIT',
                'declared_deviations'
            );
        }
    }

    /**
     * The name of a batch this reception sent animals to.
     *
     * @param list<array{batch_id: int, own: bool, renspa: ?string, name: ?string}> $targets
     */
    private function targetName(int $batchId, array $targets, EntryOrderDteEntity $dte): string
    {
        foreach ($targets as $target) {
            if ($target['batch_id'] === $batchId && $target['name'] !== null) {
                return $target['name'];
            }
        }

        $name = $dte->batchName($batchId);

        if ($name === null || $name === '') {
            // Counted into a batch the DTE had not named yet: its own name.
            $name = Batch::withoutGlobalScopes()->whereKey($batchId)->value('name');
        }

        return $name !== null && $name !== '' ? (string) $name : "Lote #{$batchId}";
    }

    /** The name of a batch the plan sends animals to, as its rules carry it. */
    private function planBatchName(EntryDestinationPlan $plan, int $batchId): string
    {
        foreach ($plan->rulesTo($batchId) as $rule) {
            if ($rule->getBatchName() !== null) {
                return $rule->getBatchName();
            }
        }

        return "Lote #{$batchId}";
    }

    /**
     * A registration ("Registrar ingreso", "Registrar viaje") records what already happened at the
     * chute: every animal that came off the truck has its caravan, and the head of the DTE that did
     * not come off are declared with why. Nothing of its DTE is left in transit.
     *
     * @throws EntryDteValidationException
     */
    public static function assertNothingLeftInTransit(EntryOrderDteEntity $dte): void
    {
        $left = $dte->pendingCount();

        if ($left === 0) {
            return;
        }

        $heads = $left === 1 ? '1 caravana' : "{$left} caravanas";

        throw new EntryDteValidationException('La recepción tiene datos para corregir.', [[
            'field' => 'animals',
            'code' => 'CARAVANS_MISSING',
            'message' => "Faltan {$heads} del {$dte->label()}: en un registro cada animal que bajó lleva su caravana. "
                . 'Cargalas, o declará cuántas cabezas no bajaron y por qué.',
        ]], []);
    }

    /**
     * Once per reception, not per caravan: a single point in the batch's series for the arrival.
     * Called after the order is saved, so the received caravans already count.
     *
     * @param array<string, mixed> $metadata what receive() returned
     */
    public function settleBatch(EntryOrderEntity $order, array $metadata): void
    {
        foreach ($metadata['batches'] ?? [] as $batch) {
            if (($batch['caravans'] ?? 0) > 0) {
                $this->batchWeightService->recordArrival(
                    (int) $batch['batch_id'],
                    new \DateTimeImmutable((string) ($batch['date'] ?? $metadata['received_at'])),
                    (int) $batch['caravans'],
                    (int) ($batch['weighed'] ?? 0),
                    (float) ($batch['total_weight'] ?? 0.0)
                );
            }
        }
    }

    /**
     * The batch each line goes to, and whether it is an own batch (a destination) or the order's
     * transit batch. The destinations used are checked again: a batch may have been closed since
     * they were declared. A caravan the batch type does not receive (a heifer into "Novillitos de
     * Recría") goes to the transit batch instead, with a warning: a reception is never stopped by
     * where an animal should go (BatchEntryGuard decides it later, at the assignment).
     *
     * @param list<array<string, mixed>> $rows validated lines
     * @param list<array{code: string, message: string}> $warnings receives the caravans sent to transit
     * @return list<array{batch_id: int, own: bool, renspa: ?string, name: ?string}>
     *
     * @throws EntryOrderDomainException
     */
    private function targets(EntryOrderEntity $order, array $rows, array &$warnings = []): array
    {
        $troop = $order->getTroop();
        $ids = [];

        foreach ($rows as $row) {
            $sex = AnimalSex::from($troop->sexComposition?->inheritedSex()?->value ?? (string) $row['sex']);
            $line = self::categoryOf($troop, $row['category_position'], $sex);

            // A caravan no rule takes (a line distributed by breed, and the caravan of none of its
            // breeds) goes to the transit batch: created here when the order had no need of it.
            if (!($row['to_transit'] ?? false) && ($row['batch_id'] ?? null) === null
                && $order->destinationFor($line, $row['breed_position'] ?? null, $sex) === null) {
                $this->orderFactory->createTransitBatch($order);
            }

            // Distributed by animal, the line names its batch; otherwise the order's distribution says.
            $ids[] = match (true) {
                ($row['to_transit'] ?? false) && $order->getBatchId() !== null => (int) $order->getBatchId(),
                ($row['batch_id'] ?? null) !== null => (int) $row['batch_id'],
                default => $order->batchFor($line, $row['breed_position'] ?? null, $sex),
            };
        }

        $own = array_values(array_filter(array_unique($ids), fn (int $id) => $id !== $order->getBatchId()));
        $batches = $this->destinationValidator->assertUsable($own, true);
        $ids = $this->sendMisfitsToTransit($order, $rows, $ids, $batches, $warnings);

        return array_map(fn (int $id) => [
            'batch_id' => $id,
            'own' => isset($batches[$id]),
            'renspa' => isset($batches[$id]) ? ($batches[$id]->getRenspa() ?? 'NO_DEFINIDO') : null,
            'name' => isset($batches[$id]) ? $batches[$id]->getName() : $order->getBatchName(),
        ], $ids);
    }

    /**
     * The lines whose own batch does not receive their category and sex, sent to the transit batch.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int> $ids the batch of each line
     * @param array<int, BatchEntity> $batches the own batches, by id
     * @param list<array{code: string, message: string}> $warnings
     * @return list<int> the batch of each line
     */
    private function sendMisfitsToTransit(EntryOrderEntity $order, array $rows, array $ids, array $batches, array &$warnings): array
    {
        $troop = $order->getTroop();
        $fit = $this->entryGuard->fit();
        $namer = new CategoryPairNamer($this->categoryRepository);
        $sent = [];

        foreach ($rows as $i => $row) {
            $batch = $batches[$ids[$i]] ?? null;

            if ($batch === null) {
                continue;
            }

            $sex = AnimalSex::from($troop->sexComposition?->inheritedSex()?->value ?? (string) $row['sex']);
            $categoryId = self::categoryOf($troop, $row['category_position'], $sex)?->getCategoryId();

            if ($categoryId === null || $fit->accepts($batch->getBatchTypeId(), $categoryId, null, $sex)) {
                continue;
            }

            $this->orderFactory->createTransitBatch($order);
            $ids[$i] = (int) $order->getBatchId();
            $key = "{$batch->getId()}|{$categoryId}|{$sex->value}";
            $sent[$key] ??= ['batch' => $batch, 'what' => $namer->name($categoryId, null, $sex), 'caravans' => []];
            $sent[$key]['caravans'][] = (string) $row['caravana'];
        }

        foreach ($sent as $group) {
            $count = count($group['caravans']);
            $warnings[] = [
                'code' => 'BATCH_DOES_NOT_TAKE_CATEGORY',
                'message' => ($count === 1 ? "1 caravana ({$group['caravans'][0]}) es " : "{$count} caravanas son ")
                    . "{$group['what']} y el lote '{$group['batch']->getName()}' es de {$fit->typeName($group['batch']->getBatchTypeId())}: "
                    . ($count === 1 ? 'quedó' : 'quedaron') . ' en el lote de tránsito ' . "'{$order->getBatchName()}'. Asignala" . ($count === 1 ? '' : 's') . ' a un lote que la' . ($count === 1 ? '' : 's') . ' reciba.',
            ];
        }

        return $ids;
    }

    /**
     * The entry day of each line: the day of the reception, unless the caravan identifies a head
     * received by count before — then the day that head arrived.
     *
     * @param list<array{batch_id: int, own: bool, renspa: ?string, name: ?string}> $targets
     * @return list<string>
     */
    private function entryDates(EntryOrderDteEntity $dte, ReceiveDTO $dto, array $targets): array
    {
        if ($dto->receivedHeadCount !== null || $dte->getHeadsReceivedAt() === null) {
            return array_fill(0, count($targets), $dto->receivedAt);
        }

        return array_map(
            fn (array $step) => $step['identifies'] ? (string) $dte->getHeadsReceivedAt() : $dto->receivedAt,
            $dte->identificationOf(array_map(fn (array $t) => $t['batch_id'], $targets))
        );
    }

    /** "del lote Recría", "de otro lote": Spanish contracts "de el" into "del". */
    private static function ofBatch(string $label): string
    {
        return str_starts_with($label, 'el ') ? 'del ' . substr($label, 3) : "de {$label}";
    }

    /**
     * @param list<array{batch_id: int, own: bool, renspa: ?string, name: ?string}> $targets
     */
    private function batchLabel(int $batchId, array $targets): string
    {
        foreach ($targets as $target) {
            if ($target['batch_id'] === $batchId && $target['name'] !== null) {
                return "el lote {$target['name']}";
            }
        }

        return 'otro lote';
    }

    /**
     * Every line checked, and its written breed, coat and category turned into the order's lines.
     * `$receptionBatchIds`: the batches the reception names by itself, which may take head too.
     *
     * @param list<int> $receptionBatchIds
     * @return array{dte: EntryOrderDteEntity, sheet: ?EntryOrderReceiptSheetEntity, warnings: list<array{code: string, message: string, row?: int}>, rows: list<array<string, mixed>>}
     *
     * @throws EntryDteValidationException
     */
    private function validate(EntryOrderEntity $order, ReceiveDTO $dto, array $receptionBatchIds = []): array
    {
        $troop = $order->getTroop();
        $header = [];
        $rows = [];
        $warnings = [];

        $sheet = $dto->receiptSheetId !== null ? $order->findReceiptSheet($dto->receiptSheetId) : null;
        $dte = $this->findDte($order, $dto, $sheet);

        if ($dte === null) {
            throw new EntryDteValidationException('La recepción tiene datos para corregir.', [
                $this->error('dte_id', 'DTE_NOT_IN_ORDER', 'El DTE no pertenece a esta orden.'),
            ], []);
        }

        // Nothing is received on head without their paper: it is attached first ("Cargar DTE").
        if (!$dte->isDocumented()) {
            throw new EntryDteValidationException('La recepción tiene datos para corregir.', [
                $this->error('dte_id', 'DTE_REQUIRED', 'Falta el DT-e de este ingreso: cargalo con "Cargar DTE" antes de recibir. ' . EntryOrderDteEntity::REQUIRED_MESSAGE),
            ], []);
        }

        if ($sheet !== null && $sheet->getDteId() !== $dte->getId()) {
            $header[] = $this->error('receipt_sheet_id', 'SHEET_NOT_OF_DTE', "La hoja {$sheet->label()} no es del {$dte->label()}.");
        }

        if ($sheet?->getStatus() === ReceiptSheetStatus::REPLACED) {
            $warnings[] = [
                'code' => 'RECEIPT_SHEET_REPLACED',
                'message' => "La hoja {$sheet->label()} había sido reemplazada por una más nueva. Se cargó igual: lo que dice el papel pasó.",
            ];
        }

        $byHead = $dto->receivedHeadCount !== null;
        $uncaravaned = $dte->getUncaravanedHeadCount();
        $open = $order->getStatus()->acceptsReception();

        if (!$open && ($byHead || $uncaravaned === 0)) {
            $header[] = $this->error('dte_id', 'ORDER_NOT_RECEIVING', "La orden {$order->getCode()} está {$order->getStatus()->label()} y no tiene hacienda por recibir.");
        } elseif (!$open && count($dto->animals) > $uncaravaned) {
            $header[] = $this->error('animals', 'CARAVANS_EXCEED_UNCARAVANED', "La orden está {$order->getStatus()->label()}: sólo se pueden cargar las caravanas de las {$uncaravaned} cabezas recibidas sin caravana.");
        } elseif ($byHead ? $dte->pendingCount() === 0 : $dte->toIdentifyCount() === 0) {
            $header[] = $this->error('dte_id', 'DTE_NOTHING_PENDING', "El {$dte->label()} no tiene cabezas en tránsito.");
        }

        if ($byHead && count($dto->animals) > $uncaravaned + $dto->receivedHeadCount) {
            $header[] = $this->error(
                'received_head_count',
                'CARAVANS_EXCEED_HEADS',
                'Se cargaron ' . count($dto->animals) . " caravanas para {$dto->receivedHeadCount} cabezas recibidas: no puede haber más caravanas que cabezas."
            );
        }

        if ($dto->receivedAt > now()->toDateString()) {
            $header[] = $this->error('received_at', 'DATE_IN_FUTURE', 'La fecha de recepción no puede ser futura.');
        } elseif ($dte->getDteDate() !== null && $dto->receivedAt < $dte->getDteDate()) {
            $header[] = $this->error(
                'received_at',
                'RECEIVED_BEFORE_DTE',
                sprintf(
                    'La hacienda no pudo llegar antes de que se emitiera su DTE (del %s).',
                    CarbonImmutable::parse((string) $dte->getDteDate())->format('d/m/Y')
                )
            );
        }

        if ($byHead && $dto->receivedHeadCount > 0) {
            $possible = array_values(array_unique([...$order->possibleBatchIds(), ...$receptionBatchIds]));
            $split = array_filter($dto->headsByBatch, fn (int $count) => $count > 0);

            if ($split === [] && count($possible) > 1) {
                $header[] = $this->error('heads_by_batch', 'PENDING_SPLIT_REQUIRED', 'La hacienda va a más de un lote: indicá cuántas cabezas fueron a cada uno.');
            } elseif ($split !== [] && array_diff(array_keys($split), $possible) !== []) {
                $header[] = $this->error('heads_by_batch', 'PENDING_SPLIT_UNKNOWN_BATCH', 'Una parte de las cabezas va a un lote que no es destino de esta orden.');
            } elseif ($split !== [] && array_sum($split) !== $dto->receivedHeadCount) {
                $header[] = $this->error(
                    'heads_by_batch',
                    'PENDING_SPLIT_MISMATCH',
                    'Las cabezas por lote suman ' . array_sum($split) . ", pero se recibieron {$dto->receivedHeadCount}."
                );
            }
        }

        if ($dto->animals === [] && $dto->missingHeadCount === 0 && !$byHead) {
            $header[] = $this->error('animals', 'NOTHING_TO_RECEIVE', 'La recepción no trae ninguna caravana.');
        }

        if (!$byHead && $dto->missingHeadCount > 0) {
            $left = max(0, $dte->pendingCount() - max(0, count($dto->animals) - $uncaravaned));

            if ($dto->reason === null) {
                $header[] = $this->error('reason', 'REASON_REQUIRED', 'Indicá por qué no van a llegar.');
            }

            if ($dto->missingHeadCount > $left) {
                $header[] = $this->error('missing_head_count', 'MISSING_EXCEEDS_PENDING', "Después de esta recepción quedan {$left} cabezas en tránsito: no pueden faltar {$dto->missingHeadCount}.");
            }
        }

        $inherited = $troop->sexComposition?->inheritedSex();
        $breeds = $troop->breedsByPosition();
        $existing = Caravan::withoutGlobalScopes()
            ->whereIn('identification', array_values(array_filter(array_column($dto->animals, 'caravana'))))
            ->pluck('identification')
            ->map(fn ($id) => mb_strtoupper((string) $id))
            ->flip();
        $seen = [];
        // An average is one weight for many lines: out of range, it is said once.
        $average = $sheet?->getWeighingMode() === WeighingMode::AVERAGE;
        $warnedWeights = [];
        $resolver = $this->resolverFor($dto);
        $resolved = [];

        foreach ($dto->animals as $i => $row) {
            $row['other_breed'] = null;
            $tag = $row['caravana'];
            $upper = mb_strtoupper($tag);

            if ($tag === '') {
                $rows[] = $this->rowError($i, 'caravana', 'CARAVAN_MISSING', 'Falta el número de caravana.');
            } elseif (isset($seen[$upper])) {
                $rows[] = $this->rowError($i, 'caravana', 'CARAVAN_DUPLICATED', "La caravana {$tag} está repetida en la recepción (fila " . ($seen[$upper] + 1) . ').');
            } elseif (isset($existing[$upper])) {
                $rows[] = $this->rowError($i, 'caravana', 'CARAVAN_EXISTS', "La caravana {$tag} ya existe en el sistema: revisá la lectura.");
            }

            if ($tag !== '') {
                $seen[$upper] ??= $i;
            }

            if ($inherited === null) {
                if ($row['sex'] === null) {
                    $rows[] = $this->rowError($i, 'sex', 'SEX_MISSING', 'La tropa es de ambos sexos: indicá si es macho (M) o hembra (H).');
                } elseif (AnimalSex::tryFrom($row['sex']) === null) {
                    $rows[] = $this->rowError($i, 'sex', 'SEX_INVALID', "'{$row['sex']}' no es un sexo: M o H.");
                }
            } elseif ($row['sex'] !== null && $row['sex'] !== $inherited->value) {
                $rows[] = $this->rowError($i, 'sex', 'SEX_CONTRADICTS_ORDER', "La orden es de {$troop->sexComposition->label()}.");
            }

            $sex = $inherited ?? AnimalSex::tryFrom((string) $row['sex']);
            $categoryWritten = $row['category_text'] !== null && $troop->categoriesByPosition() !== [];

            if ($categoryWritten && $row['category_position'] !== null) {
                $rows[] = $this->rowError($i, 'category_text', 'REFERENCE_CONFLICT', 'El renglón trae la categoría dos veces: por número y escrita. Dejá una.');
            } elseif ($categoryWritten) {
                $match = $resolver->categoryLine($troop, $row['category_text'], $sex);
                $row['category_position'] = $match->isMatched() ? $match->position : null;

                if ($match->isError()) {
                    $rows[] = $this->matchError($i, $match);
                }
            }

            if (!$categoryWritten || $row['category_position'] !== null) {
                foreach ($this->categoryErrors($troop, $row['category_position'], $sex) as [$code, $message]) {
                    $rows[] = $this->rowError($i, $categoryWritten ? 'category_text' : 'category_position', $code, $message);
                }
            }

            $breedWritten = $row['breed_text'] !== null || $row['color_text'] !== null;

            if ($breedWritten && $row['breed_position'] !== null) {
                $rows[] = $this->rowError($i, 'breed_text', 'REFERENCE_CONFLICT', 'El renglón trae la raza dos veces: por letra y escrita. Dejá una.');
            } elseif ($breedWritten) {
                // The animal's category, when known, tells apart one breed declared for two categories.
                $line = $sex !== null ? self::categoryOf($troop, $row['category_position'], $sex) : null;
                $match = $resolver->breedLine($troop, (string) $row['breed_text'], $row['color_text'], $line?->getPosition());

                if ($match->isMatched()) {
                    $row['breed_position'] = $match->position;
                } elseif ($match->isOutsideOrder()) {
                    $row['other_breed'] = ['breed_id' => $match->breedId, 'color_id' => $match->colorId, 'label' => (string) $match->label];
                    $warnings[] = [
                        'row' => $i,
                        'code' => 'BREED_NOT_IN_ORDER',
                        'message' => "La caravana {$tag} es {$match->label}, una raza que la compra no declara: se recibe así y queda una novedad.",
                    ];
                } else {
                    $rows[] = $this->matchError($i, $match);
                }
            } elseif ($row['breed_position'] !== null && !isset($breeds[$row['breed_position']])) {
                $rows[] = $this->rowError($i, 'breed_position', 'BREED_UNKNOWN', 'La orden no declara esa raza.');
            } elseif ($row['breed_position'] === null && $troop->hasSeveralBreeds()) {
                // A line with a breed of its own: the caravan is of it, nothing to ask.
                $line = $sex !== null ? self::categoryOf($troop, $row['category_position'], $sex) : null;
                $forLine = $line !== null ? $troop->breedsForLine($line->getPosition()) : [];

                if (count($forLine) === 1) {
                    $row['breed_position'] = (int) array_key_first($forLine);
                } else {
                    $warnings[] = ['row' => $i, 'code' => 'BREED_UNDECLARED', 'message' => "La caravana {$tag} queda sin raza declarada."];
                }
            }

            // A breed the purchase declared for another category: received as it is, and reported.
            $row['cross_breed'] = null;
            if ($row['breed_position'] !== null && isset($breeds[$row['breed_position']]) && $sex !== null) {
                $line = self::categoryOf($troop, $row['category_position'], $sex);
                $breed = $breeds[$row['breed_position']];

                if ($line !== null && !$breed->appliesTo($line->getPosition())) {
                    $row['cross_breed'] = "{$breed->getLabel()} en {$line->getCategoryName()}";
                    $warnings[] = [
                        'row' => $i,
                        'code' => 'BREED_NOT_OF_CATEGORY',
                        'message' => "La caravana {$tag} es {$line->getCategoryName()} {$breed->getLabel()}: la compra declaró esa raza para otra categoría. Se recibe así y queda una novedad.",
                    ];
                }
            }

            $weight = $row['weight'];
            // A sheet weighed with one average, or a line given its category's average.
            $rowAverage = $average || ($row['weight_is_average'] ?? false);
            if ($weight !== null && $weight <= 0) {
                $rows[] = $this->rowError($i, 'weight', 'WEIGHT_INVALID', 'El peso tiene que ser mayor que cero.');
            } elseif ($weight !== null && (($troop->minWeight !== null && $weight < $troop->minWeight) || ($troop->maxWeight !== null && $weight > $troop->maxWeight))
                && !($rowAverage && isset($warnedWeights[(string) $weight]))) {
                $warnedWeights[(string) $weight] = true;
                $warnings[] = [
                    ...($rowAverage ? [] : ['row' => $i]),
                    'code' => 'WEIGHT_OUT_OF_RANGE',
                    'message' => ($rowAverage ? "El peso promedio de {$weight} kg" : "{$weight} kg") . ' está fuera del rango declarado en la compra ('
                        . ($troop->minWeight ?? '—') . ' a ' . ($troop->maxWeight ?? '—') . ' kg). Revisá la lectura.',
                ];
            }

            if ($row['body_condition'] !== null && !self::isBodyCondition($row['body_condition'])) {
                $rows[] = $this->rowError($i, 'body_condition', 'BODY_CONDITION_INVALID', self::bodyConditionMessage($row['body_condition']));
            }

            $resolved[] = $row;
        }

        if ($header !== [] || $rows !== []) {
            throw new EntryDteValidationException('La recepción tiene datos para corregir.', $header, $rows);
        }

        return ['dte' => $dte, 'sheet' => $sheet, 'warnings' => $warnings, 'rows' => $resolved];
    }

    /**
     * The resolver of written breeds and categories. The catalog is only read when some line
     * wrote a breed: a breed outside the order is looked up there.
     */
    private function resolverFor(ReceiveDTO $dto): TroopLineResolver
    {
        foreach ($dto->animals as $row) {
            if ($row['breed_text'] !== null || $row['color_text'] !== null) {
                return new TroopLineResolver($this->breedRepository->getAll());
            }
        }

        return new TroopLineResolver();
    }

    /**
     * A written cell that does not name one line: the reason, and what it could say instead.
     *
     * @return array{row: int, field: string, code: string, message: string, candidates: list<string>}
     */
    private function matchError(int $row, TroopLineMatch $match): array
    {
        return [...$this->rowError($row, $match->field, (string) $match->code, (string) $match->message), 'candidates' => $match->candidates];
    }

    /**
     * How many caravans of the reception came with each finding.
     *
     * @param EntryOrderAnimalEntity[] $animals
     * @return array<string, int>
     */
    private static function findingCounts(array $animals): array
    {
        $counts = [];

        foreach ($animals as $animal) {
            foreach ($animal->getArrivalFindings() as $finding) {
                $counts[$finding->value] = ($counts[$finding->value] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * What is wrong with the category of a line: a number the order does not declare, one its sex
     * does not admit, or none when its sex admits several. Nothing to say while its sex is unknown.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function categoryErrors(EntryTroop $troop, ?int $position, ?AnimalSex $sex): array
    {
        $lines = $troop->categoriesByPosition();

        if ($lines === []) {
            return [];
        }

        if ($position !== null) {
            $line = $lines[$position] ?? null;

            if ($line === null) {
                return [['CATEGORY_UNKNOWN', "La orden no declara la categoría {$position}."]];
            }

            return $sex !== null && !$line->admits($sex)
                ? [['CATEGORY_CONTRADICTS_SEX', "La categoría {$line->getCategoryName()} no admite " . self::sexWord($sex) . '.']]
                : [];
        }

        if ($sex === null) {
            return [];
        }

        $candidates = $troop->categoriesAdmitting($sex);

        return match (count($candidates)) {
            1 => [],
            0 => [['CATEGORY_NONE_FOR_SEX', 'Ninguna categoría de la orden admite ' . self::sexWord($sex) . '.']],
            default => [['CATEGORY_MISSING', 'Indicá la categoría: ' . implode(', ', array_map(
                fn (EntryOrderCategoryEntity $c) => "{$c->getPosition()} {$c->getCategoryName()}",
                $candidates
            )) . '.']],
        };
    }

    /**
     * The category line of a valid line: the one it declares, or the only one its sex admits.
     */
    private static function categoryOf(EntryTroop $troop, ?int $position, AnimalSex $sex): ?EntryOrderCategoryEntity
    {
        if ($position !== null) {
            return $troop->categoriesByPosition()[$position] ?? null;
        }

        $candidates = $troop->categoriesAdmitting($sex);

        return count($candidates) === 1 ? reset($candidates) : null;
    }

    private static function sexWord(AnimalSex $sex): string
    {
        return $sex === AnimalSex::MALE ? 'machos' : 'hembras';
    }

    private function findDte(EntryOrderEntity $order, ReceiveDTO $dto, ?EntryOrderReceiptSheetEntity $sheet): ?EntryOrderDteEntity
    {
        $id = $dto->dteId ?? $sheet?->getDteId();

        foreach ($order->getDtes() as $dte) {
            if ($id !== null && $dte->getId() === $id) {
                return $dte;
            }
        }

        if ($dto->dteNumber !== null) {
            return $order->findDteByNumber($dto->dteNumber);
        }

        // "Registrar ingreso" without the paper: the head just recorded on the order, not stored yet.
        return $id === null ? ($order->unsavedDtes()[0] ?? null) : null;
    }

    /**
     * The official body condition scale: 1 to 5, in steps of 0.5.
     */
    public static function isBodyCondition(float $score): bool
    {
        return $score >= 1 && $score <= 5 && fmod($score * 2, 1.0) === 0.0;
    }

    private static function bodyConditionMessage(float $score): string
    {
        return "El estado corporal {$score} no está en la escala oficial: de 1 a 5, de 0,5 en 0,5 (1 · 1,5 · 2 … 5).";
    }

    /**
     * What every caravan of the reception takes from the order: where it comes from and which breed
     * line it has when the order declares only one.
     *
     * @return array{renspa: string, provenance: array<string, mixed>, single_breed: ?EntryOrderBreedEntity}
     */
    private function origin(EntryOrderEntity $order, EntryOrderDteEntity $dte): array
    {
        $troop = $order->getTroop();
        $breeds = $troop->breedsByPosition();
        // The order's origin farm, read inside its own company. A farm without RENSPA leaves the
        // caravan's origin as NO_DEFINIDO, the caravans' convention for an unknown RENSPA.
        $renspa = (string) (Farm::withoutGlobalScopes()
            ->where('company_id', $order->getCompanyId())
            ->whereKey($troop->farmId)
            ->value('renspa') ?? 'NO_DEFINIDO');

        return [
            'renspa' => $renspa,
            'provenance' => (new CaravanProvenance(
                originRenspa: $renspa,
                originProviderId: $troop->providerId,
                dteNumber: $dte->getDteNumber(),
                auctionName: $troop->auctionNumber,
                extraData: ['entry_order_code' => $order->getCode(), 'source' => 'ENTRY_ORDER']
            ))->toArray(),
            'single_breed' => count($breeds) === 1 ? reset($breeds) : null,
        ];
    }

    /**
     * The animal is in the field from today: its caravan is created in the order's batch with its
     * entry date, weight and body condition if taken, and its PURCHASE movement. The weight of a
     * sheet weighed with one average is recorded as such.
     *
     * A breed outside the order is the catalog's breed and coat written on the line.
     *
     * @param array<string, mixed> $row a validated line, its breed and category resolved
     * @param array{renspa: string, provenance: array<string, mixed>, single_breed: ?EntryOrderBreedEntity} $origin
     * @param array{batch_id: int, own: bool, renspa: ?string, name: ?string} $target where it enters
     * @param string $receivedAt its entry day
     */
    private function enter(
        EntryOrderEntity $order,
        EntryOrderDteEntity $dte,
        array $row,
        array $origin,
        ReceiveDTO $dto,
        ?int $userId,
        ?EntryOrderReceiptSheetEntity $sheet,
        array $target,
        string $receivedAt
    ): EntryOrderAnimalEntity {
        $troop = $order->getTroop();
        $sex = $troop->sexComposition?->inheritedSex()?->value ?? (string) $row['sex'];
        $otherBreed = $row['other_breed'];
        $breedLine = $otherBreed !== null ? null : ($row['breed_position'] !== null ? $troop->breedsByPosition()[$row['breed_position']] : $origin['single_breed']);
        $categoryLine = self::categoryOf($troop, $row['category_position'], AnimalSex::from($sex));
        $weight = $row['weight'];
        // Entering an own batch directly: the farm's RENSPA, and the seller's kept in the provenance.
        $renspa = $target['own'] ? (string) $target['renspa'] : $origin['renspa'];
        $provenance = $target['own']
            ? [...$origin['provenance'], 'assigned_to_own_batch_at' => $receivedAt]
            : $origin['provenance'];

        $caravan = Caravan::create([
            'company_id' => $order->getCompanyId(),
            'batch_id' => $target['batch_id'],
            'provider_id' => $troop->providerId,
            'renspa' => $renspa,
            'identification' => $row['caravana'],
            'category_id' => $categoryLine?->getCategoryId(),
            'subcategory_id' => null,
            'sex' => $sex,
            'teeth' => 0,
            'breed_id' => $otherBreed['breed_id'] ?? $breedLine?->getBreedId(),
            'color_id' => $otherBreed !== null ? $otherBreed['color_id'] : $breedLine?->getColorId(),
            'entry_weight' => $weight,
            'entry_date' => $receivedAt,
            // The day it arrived, not the day it was loaded: the observer only stamps "now"
            // when the caller does not know the real date.
            'batch_assigned_at' => $receivedAt,
            'provenance_metadata' => $provenance,
        ]);

        $document = $dte->isDocumented() ? "DTE {$dte->getDteNumber()}" : 'sin DTE';
        $where = $sheet !== null
            ? "{$order->getCode()}, {$document}, hoja {$sheet->label()}"
            : "{$order->getCode()}, {$document}";

        if ($weight !== null) {
            // A sheet weighed with one average, or a line given its category's average.
            $average = $sheet?->getWeighingMode() === WeighingMode::AVERAGE || ($row['weight_is_average'] ?? false);

            // The caravan is new, so this weight is its first and the current one.
            $this->weighingRecorder->record((int) $caravan->id, WeighingReading::typical(
                (float) $weight,
                new \DateTimeImmutable($receivedAt),
                WeighingTypeCode::ENTRY,
                WeighingSource::ENTRY,
                ($average ? 'Peso promedio de ingreso' : 'Pesaje de ingreso') . " ({$where})",
                $average ? WeighingMethod::AVERAGE : WeighingMethod::INDIVIDUAL
            ));
        }

        if ($row['body_condition'] !== null) {
            CaravanBodyCondition::create([
                'caravan_id' => $caravan->id,
                'score' => $row['body_condition'],
                'current' => true,
                'assessed_at' => $receivedAt,
                'source' => CaravanBodyCondition::SOURCE_ENTRY_RECEPTION,
                'entry_order_receipt_sheet_id' => $sheet?->getId(),
                'notes' => "Estado corporal de ingreso ({$where})",
            ]);
        }

        $movement = CaravanMovement::create([
            'caravan_id' => $caravan->id,
            'company_id' => $order->getCompanyId(),
            'to_batch_id' => $caravan->batch_id,
            'provider_id' => $caravan->provider_id,
            'renspa' => $caravan->renspa,
            'from_renspa' => $origin['renspa'],
            'type' => 'PURCHASE',
            'movement_date' => $receivedAt,
            'provenance_metadata' => $caravan->provenance_metadata,
            'observations' => $dte->isDocumented()
                ? "Ingreso por DTE {$dte->getDteNumber()} de la orden {$order->getCode()}"
                : "Ingreso sin DTE de la orden {$order->getCode()}",
        ]);

        return new EntryOrderAnimalEntity(
            id: null,
            caravanId: (int) $caravan->id,
            identification: $row['caravana'],
            sex: $sex,
            breedPosition: $breedLine?->getPosition(),
            caravanMovementId: (int) $movement->id,
            entryWeight: $weight,
            receivedAt: $receivedAt,
            receptionMethod: $dto->method,
            receivedByUserId: $userId,
            categoryPosition: $categoryLine?->getPosition(),
            arrivalFindings: $row['arrival_findings'],
            receiptSheetId: $sheet?->getId()
        );
    }

    /**
     * @return array{field: string, code: string, message: string}
     */
    private function error(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }

    /**
     * @return array{row: int, field: string, code: string, message: string}
     */
    private function rowError(int $row, string $field, string $code, string $message): array
    {
        return ['row' => $row, 'field' => $field, 'code' => $code, 'message' => $message];
    }
}
