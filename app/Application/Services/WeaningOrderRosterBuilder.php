<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\Cact01\Cact01SubmissionDTO;
use App\Application\DTOs\WeaningOrders\EmitWeaningOrderDTO;
use App\Core\Entities\WeaningOrderAnimalEntity;
use App\Core\Entities\WeaningOrderDestinationEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\TransferOrderCategoryMode;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IActivityRepository;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Interfaces\IWeaningOrderRepository;
use App\Core\Services\BatchCategoryFit;
use App\Core\Services\CategoryTransitionPolicy;
use App\Core\ValueObjects\TerminalBatchTypes;

/**
 * Turns what the weaning screen decided into the destinations and the roll of an order, and
 * checks what an ORDER needs — which is less than what an execution needs.
 *
 * A calf may be left without a weaning batch (it is decided at the chute), and a batch to be
 * created may leave its management system for the scan to ask. What cannot be left open is that
 * every calf is a nursing calf of the company, and that every batch named lives in the order's
 * destination activity — which the batches themselves say: one order, one activity.
 *
 * Used by creating, by rewriting a draft, by issuing it and by registering, so all of them agree on
 * what a valid weaning order is.
 */
final class WeaningOrderRosterBuilder
{
    public const WEANING_BATCH_TYPE = 'WEANING';

    /** Batches that never receive weaned calves. */
    public const NOT_WEANING_DESTINATIONS = [...TerminalBatchTypes::ALL, 'INTERNAL_CONSUMPTION'];
    private const FALLBACK_ACTIVITY = 'CRIA';

    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly IBatchRepository $batchRepository,
        private readonly IBatchTypeRepository $batchTypeRepository,
        private readonly IActivityRepository $activityRepository,
        private readonly CategoryTargetValidator $categoryTargets,
        private readonly OpenOrderCommitmentChecker $commitments,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly CategoryTransitionPolicy $transitionPolicy = new CategoryTransitionPolicy()
    ) {
    }

    /**
     * The stage weaned calves go to: the activity the WEANING batch type belongs to. Nobody
     * chooses it — it is the one stage a weaning batch can be of — but the order declares it, and
     * every destination is checked against it.
     *
     * @throws WeaningOrderDomainException
     */
    public function destinationActivityId(int $companyId): int
    {
        $type = $this->batchTypeRepository->findByCodeAndCompany(self::WEANING_BATCH_TYPE, $companyId);

        if ($type === null) {
            throw WeaningOrderDomainException::domainError('El tipo de lote Destete no está habilitado para la empresa.', 'WEANING_BATCH_TYPE_MISSING');
        }

        $activityId = $type->getActivityId() ?? $this->activityRepository->findByCode(self::FALLBACK_ACTIVITY)?->getId();

        if ($activityId === null) {
            throw WeaningOrderDomainException::domainError('No se encontró la actividad de los lotes de destete.', 'DESTINATION_ACTIVITY_NOT_FOUND');
        }

        return (int) $activityId;
    }

    /** Which batch types receive which categories, for the company's catalog. */
    public function categoryFit(int $companyId): BatchCategoryFit
    {
        return new BatchCategoryFit($this->batchTypeRepository->findAllActiveWithAcceptedCategories());
    }

    /**
     * Every calf goes to a batch that receives the category it will have: the one the order
     * declares, or its own when it keeps it. A new weaning batch, and the general types
     * (Destete, Operativo), receive any. An order that decides the category at the chute is
     * checked when it is executed, once the category is known.
     *
     * @param WeaningOrderDestinationEntity[] $destinations
     * @param WeaningOrderAnimalEntity[] $animals
     * @param array<int, array{label: string, batch_id: ?int, category_id?: ?int, subcategory_id?: ?int}> $facts
     *
     * @throws WeaningOrderDomainException
     */
    private function assertDestinationsTakeTheCalves(array $destinations, array $animals, array $facts, int $companyId): void
    {
        $byKey = [];
        foreach ($destinations as $destination) {
            $byKey[$destination->getKey()] = $destination;
        }

        $fit = null;
        $refused = [];

        foreach ($animals as $animal) {
            $destination = $byKey[$animal->getDestinationKey() ?? ''] ?? null;
            $fact = $facts[$animal->getCaravanId()] ?? null;

            if ($destination === null || $fact === null || $destination->isNewBatch()) {
                continue;
            }

            $batchId = $destination->staysInPlace() ? $fact['batch_id'] : $destination->getTargetBatchId();
            $batch = $batchId !== null ? $this->batchRepository->findById($batchId) : null;

            [$categoryId, $subcategoryId] = $animal->hasTargetCategory()
                ? [(int) $animal->getTargetCategoryId(), $animal->getTargetSubcategoryId()]
                : [$fact['category_id'] ?? null, $fact['subcategory_id'] ?? null];

            if ($batch === null || $categoryId === null) {
                continue;
            }

            $fit ??= $this->categoryFit($companyId);

            $sex = AnimalSex::tryFrom((string) ($fact['sex'] ?? ''));

            if (!$fit->accepts($batch->getBatchTypeId(), $categoryId, $subcategoryId, $sex)) {
                $refused[$fact['label']] = "el lote '{$batch->getName()}' es de {$fit->typeName($batch->getBatchTypeId())}, que no recibe "
                    . $this->pairName($categoryId, $subcategoryId, $sex);
            }
        }

        if ($refused !== []) {
            throw $this->calvesRefused($refused, 'BATCH_DOES_NOT_TAKE_CATEGORY', ' Elegí otro lote o cambiá la categoría nueva.');
        }
    }

    /**
     * One refusal for several calves: "TAG: reason. TAG: reason." as the message, and each calf on
     * its own row with its reason, so the screen marks it on the grid.
     *
     * @param array<string, string> $reasonByLabel
     */
    private function calvesRefused(array $reasonByLabel, string $code, string $hint = ''): WeaningOrderDomainException
    {
        $sentences = [];
        $byTag = [];
        foreach ($reasonByLabel as $label => $reason) {
            $sentences[] = "{$label}: {$reason}";
            $byTag[(string) $label] = ucfirst($reason) . '.' . $hint;
        }

        return WeaningOrderDomainException::forCalves(implode('. ', $sentences) . '.' . $hint, $code, $byTag);
    }

    /**
     * The same reason for every calf of $facts, as "TAG => reason", for {@see WeaningOrderDomainException::forCalves()}.
     *
     * @param array<int, array{label: string}> $facts
     * @return array<string, string>
     */
    private static function reasonFor(array $facts, string $reason): array
    {
        $byLabel = [];
        foreach ($facts as $fact) {
            $byLabel[$fact['label']] = $reason;
        }

        return $byLabel;
    }

    /** "Vaquillona / Vaquillona de Reposición", the way the messages name a C/S. */
    public function pairName(int $categoryId, ?int $subcategoryId, ?AnimalSex $sex = null): string
    {
        return (new CategoryPairNamer($this->categoryRepository))->name($categoryId, $subcategoryId, $sex);
    }

    /**
     * What the screen decided, split by destination activity: one order per activity, like every
     * movement. Calves going to one activity are one order, as before.
     *
     * A calf whose batch is decided at the chute cannot be split: it is refused when the batches
     * belong to several activities, because nobody knows yet which order it belongs to.
     *
     * @return list<EmitWeaningOrderDTO>
     *
     * @throws WeaningOrderDomainException
     */
    public function splitByActivity(EmitWeaningOrderDTO $dto): array
    {
        $weaningActivityId = $this->destinationActivityId($dto->companyId);
        $activityByKey = [];
        $destinationsByActivity = [];

        foreach ($dto->destinations as $destination) {
            $activityId = $this->activityOfDestination($destination, $weaningActivityId);
            $activityByKey[$destination['key']] = $activityId;
            $destinationsByActivity[$activityId][] = $destination;
        }

        if (count($destinationsByActivity) <= 1) {
            return [$dto];
        }

        $animalsByActivity = [];
        foreach ($dto->animals as $animal) {
            $activityId = $activityByKey[$animal['destination_key'] ?? ''] ?? null;

            if ($activityId === null) {
                throw WeaningOrderDomainException::domainError(
                    'Los lotes de destino son de actividades distintas y cada actividad es una orden: asigná el lote de cada cría.',
                    'MIXED_DESTINATION_ACTIVITIES'
                );
            }

            $animalsByActivity[$activityId][] = $animal;
        }

        $split = [];
        foreach ($destinationsByActivity as $activityId => $destinations) {
            $animals = $animalsByActivity[$activityId] ?? [];

            if ($animals === []) {
                continue;
            }

            // A declared order whose part names no new category (its calves keep theirs) is, for
            // that activity, an order that keeps the category.
            $declares = array_filter($animals, fn (array $a) => ($a['target_category_id'] ?? null) !== null || ($a['target_subcategory_id'] ?? null) !== null);
            $mode = $dto->categoryMode === TransferOrderCategoryMode::DECLARED && $declares === [] ? TransferOrderCategoryMode::KEEP : null;

            $split[] = $dto->withRoster($destinations, $animals, $mode);
        }

        return $split;
    }

    /**
     * How a declared destination is named to the operator: its batch, the new one's name, or «Quedan en su lote».
     *
     * @param array{target_batch_id?: ?int, new_batch_name?: ?string, label?: ?string, stays_in_place?: bool} $destination
     */
    public function destinationName(array $destination): string
    {
        if ($destination['stays_in_place'] ?? false) {
            return WeaningOrderDestinationEntity::STAY_LABEL;
        }

        if (($destination['target_batch_id'] ?? null) !== null) {
            $batch = $this->batchRepository->findById((int) $destination['target_batch_id']);

            if ($batch !== null) {
                return $batch->getName();
            }
        }

        return (string) ($destination['new_batch_name'] ?? $destination['label'] ?? 'lote de destete nuevo');
    }

    /**
     * The activity one destination lives in: an existing batch says its own (a weaning batch from
     * before batch types had one has none: it is Cría); a new weaning batch, or calves weaned where
     * they stand, are in Cría. A batch that does not exist is reported by destinations().
     *
     * @param array<string, mixed> $destination
     */
    private function activityOfDestination(array $destination, int $weaningActivityId): int
    {
        $targetBatchId = $destination['target_batch_id'] ?? null;

        if (($destination['stays_in_place'] ?? false) || $targetBatchId === null) {
            return $weaningActivityId;
        }

        return $this->batchRepository->findById((int) $targetBatchId)?->getActivityId() ?? $weaningActivityId;
    }

    /**
     * The stage the calves of an order go to, read from where they go: an existing batch says its
     * own activity; a new weaning batch, or calves weaned where they stand, stay in the weaning
     * batches' one (Cría). One order goes to one activity, like every movement: batches of two
     * activities are two orders.
     *
     * @param list<array<string, mixed>> $rawDestinations
     *
     * @throws WeaningOrderDomainException
     */
    public function destinationActivityFor(array $rawDestinations, int $companyId): int
    {
        $weaningActivityId = $this->destinationActivityId($companyId);
        /** @var array<int, list<string>> $batchesByActivity */
        $batchesByActivity = [];

        foreach ($rawDestinations as $destination) {
            $targetBatchId = $destination['target_batch_id'] ?? null;

            if (($destination['stays_in_place'] ?? false) || $targetBatchId === null) {
                $batchesByActivity[$weaningActivityId][] = ($destination['stays_in_place'] ?? false)
                    ? WeaningOrderDestinationEntity::STAY_LABEL
                    : (string) ($destination['new_batch_name'] ?? $destination['label'] ?? 'lote de destete nuevo');
                continue;
            }

            // A batch that does not exist is reported by destinations(), with its own message.
            $batch = $this->batchRepository->findById((int) $targetBatchId);
            if ($batch === null) {
                continue;
            }

            // A weaning batch from before batch types had an activity has none: it is still Cría.
            $batchesByActivity[$batch->getActivityId() ?? $weaningActivityId][] = $batch->getName();
        }

        if (count($batchesByActivity) > 1) {
            $names = [];
            foreach ($this->activityRepository->findAll($companyId) as $activity) {
                $names[(int) $activity->getId()] = $activity->getName();
            }

            $parts = [];
            foreach ($batchesByActivity as $activityId => $batches) {
                $parts[] = ($names[$activityId] ?? 'otra actividad') . ': ' . implode(', ', array_unique($batches));
            }

            throw WeaningOrderDomainException::domainError(
                'Los lotes de destino son de actividades distintas (' . implode('; ', $parts) . '). '
                . 'Una orden de destete va a una sola actividad: hacé una orden por actividad.',
                'MIXED_DESTINATION_ACTIVITIES'
            );
        }

        return array_key_first($batchesByActivity) ?? $weaningActivityId;
    }

    public function weaningBatchTypeId(int $companyId): ?int
    {
        return $this->batchTypeRepository->findByCodeAndCompany(self::WEANING_BATCH_TYPE, $companyId)?->getId();
    }

    /**
     * @return array{0: WeaningOrderDestinationEntity[], 1: WeaningOrderAnimalEntity[]}
     *
     * @throws WeaningOrderDomainException
     */
    public function build(EmitWeaningOrderDTO $dto, int $destinationActivityId): array
    {
        [$destinations, $orderKeyByScreenKey] = $this->destinations($dto->destinations, $destinationActivityId, $this->destinationActivityId($dto->companyId));
        $facts = $this->assertNursingCalves(array_column($dto->animals, 'caravan_id'), $dto->companyId);
        $animals = $this->animals($dto, $orderKeyByScreenKey, $this->targetCategories($dto, $facts), $facts);

        if ($dto->categoryMode !== TransferOrderCategoryMode::AT_CHUTE) {
            $this->assertDestinationsTakeTheCalves($destinations, $animals, $facts, $dto->companyId);
        }

        return [$destinations, $animals];
    }

    /**
     * Every calf exists in the company, has a birth record and is still at foot. Checked when the
     * order is written and again when a draft is issued: a draft may be days old.
     *
     * @param int[] $caravanIds
     * @return array<int, array{identification: ?string, label: string, death_date: ?string, batch_id: ?int, sex: string, is_nursing: ?bool, birth_date: ?string}>
     *
     * @throws WeaningOrderDomainException
     */
    public function assertNursingCalves(array $caravanIds, int $companyId): array
    {
        $caravanIds = array_values(array_unique($caravanIds));

        if (count($caravanIds) === 0) {
            throw WeaningOrderDomainException::domainError('Elegí al menos una cría.', 'EMPTY_ROLL');
        }

        $facts = $this->repository->calfFacts($caravanIds, $companyId);
        $missing = array_filter($caravanIds, fn (int $id) => !isset($facts[$id]));

        if ($missing !== []) {
            throw WeaningOrderDomainException::domainError(count($missing) . ' cría(s) de la orden no existen en la empresa.', 'CALF_NOT_FOUND');
        }

        $withoutBirth = array_filter($facts, fn (array $fact) => $fact['is_nursing'] === null);

        if ($withoutBirth !== []) {
            throw WeaningOrderDomainException::forCalves(
                'Sin registro de nacimiento: ' . implode(', ', array_column($withoutBirth, 'label')) . '. Sólo se desteta una cría con su parto registrado.',
                'NO_LINEAGE',
                self::reasonFor($withoutBirth, 'Sin registro de nacimiento: sólo se desteta una cría con su parto registrado.')
            );
        }

        // A calf that died is no longer at foot, but it was not weaned either.
        $dead = array_filter($facts, fn (array $fact) => $fact['death_date'] !== null);

        if ($dead !== []) {
            throw WeaningOrderDomainException::forCalves(
                'Registradas como muertas: ' . implode(', ', array_column($dead, 'label')) . '. No se destetan.',
                'ALREADY_DEAD',
                self::reasonFor($dead, 'Registrada como muerta: no se desteta.')
            );
        }

        // Weaning separates the calf from its mother: from then on only its tag tells it apart.
        $untagged = array_filter($facts, fn (array $fact) => $fact['identification'] === null);

        if ($untagged !== []) {
            throw WeaningOrderDomainException::forCalves(
                'Sin caravana: ' . implode(', ', array_column($untagged, 'label')) . '. Caravanealas antes de destetarlas.',
                'UNTAGGED_ANIMAL',
                self::reasonFor($untagged, 'Sin caravana: caravanealá antes de destetarla.')
            );
        }

        $weaned = array_filter($facts, fn (array $fact) => $fact['is_nursing'] === false);

        if ($weaned !== []) {
            throw WeaningOrderDomainException::forCalves(
                'Ya destetadas: ' . implode(', ', array_column($weaned, 'label')) . '.',
                'ALREADY_WEANED',
                self::reasonFor($weaned, 'Ya está destetada.')
            );
        }

        return $facts;
    }

    /**
     * An issued order commits calves. A calf pending in another open order — of weaning or of
     * transfer — would get two different answers to where it goes.
     *
     * @param int[] $caravanIds
     *
     * @throws WeaningOrderDomainException
     */
    public function assertNotCommitted(array $caravanIds, int $companyId): void
    {
        $committed = $this->commitments->committed($caravanIds, $companyId);

        if ($committed !== []) {
            throw WeaningOrderDomainException::domainError(OpenOrderCommitmentChecker::message($committed, 'cría(s)'), 'ANIMAL_IN_OPEN_ORDER');
        }
    }

    /**
     * The destinations a screen declares, checked as an order's are, keyed by the batch's name; and
     * the order key each screen key became.
     *
     * @param list<array{key: string, label: string, target_batch_id: ?int, new_batch_name: ?string, is_confined: ?bool, stays_in_place: bool}> $raw
     * @return array{0: WeaningOrderDestinationEntity[], 1: array<string, string>}
     *
     * @throws WeaningOrderDomainException
     */
    public function destinations(array $raw, int $destinationActivityId, ?int $weaningActivityId = null): array
    {
        $destinations = [];
        $orderKeyByScreenKey = [];

        foreach ($raw as $destination) {
            $staysInPlace = (bool) ($destination['stays_in_place'] ?? false);
            $hasExisting = !$staysInPlace && $destination['target_batch_id'] !== null;
            $hasNew = !$staysInPlace && $destination['new_batch_name'] !== null;

            if (!$staysInPlace && $hasExisting === $hasNew) {
                throw WeaningOrderDomainException::domainError(
                    'Cada destino es un lote existente, uno de destete nuevo con nombre o «Quedan en su lote».',
                    'INVALID_DESTINATION'
                );
            }

            if ($staysInPlace) {
                // Weaned where they stand, the calves stay in their breeding batch: in Cría.
                if ($weaningActivityId !== null && $destinationActivityId !== $weaningActivityId) {
                    throw WeaningOrderDomainException::domainError(
                        '«' . WeaningOrderDestinationEntity::STAY_LABEL . '» deja las crías en Cría, y la orden va a otra actividad.',
                        'DESTINATION_ACTIVITY_MISMATCH'
                    );
                }

                $label = WeaningOrderDestinationEntity::STAY_LABEL;
            } elseif ($hasExisting) {
                $batch = $this->batchRepository->findById((int) $destination['target_batch_id']);

                if ($batch === null || !$batch->isActive()) {
                    throw WeaningOrderDomainException::domainError('Uno de los lotes de destete no existe o está cerrado.', 'BATCH_NOT_FOUND');
                }

                // A weaning batch is the recommended destination, not the only one: an own batch of
                // any working kind may receive weaned calves. Never a death batch or a third party's.
                if ($batch->getFarmId() !== null || in_array($batch->getBatchTypeCode(), self::NOT_WEANING_DESTINATIONS, true)) {
                    throw WeaningOrderDomainException::domainError("El lote '{$batch->getName()}' no puede recibir crías destetadas.", 'NOT_A_WEANING_DESTINATION');
                }

                // Every batch lives in the order's activity. A weaning batch from before batch types
                // had an activity has none: it is still a weaning batch.
                if ($batch->getActivityId() !== null && (int) $batch->getActivityId() !== $destinationActivityId) {
                    throw WeaningOrderDomainException::domainError(
                        "El lote '{$batch->getName()}' es de {$batch->getActivityName()}, no de la actividad de destino de la orden. Una orden de destete va a una sola actividad.",
                        'DESTINATION_ACTIVITY_MISMATCH'
                    );
                }

                $label = $batch->getName();
            } else {
                // A new batch is created as a weaning batch, which lives in Cría.
                if ($weaningActivityId !== null && $destinationActivityId !== $weaningActivityId) {
                    throw WeaningOrderDomainException::domainError(
                        "El lote nuevo '{$destination['new_batch_name']}' sería un lote de destete, que es de Cría, y la orden va a otra actividad. Elegí un lote existente de esa actividad.",
                        'DESTINATION_ACTIVITY_MISMATCH'
                    );
                }

                $label = (string) $destination['new_batch_name'];
                // Only another weaning batch blocks the name: one of another type can never be the
                // destination, so sharing its name is advised against, not forbidden.
                foreach ($this->batchRepository->findAllActiveByName($label) as $existing) {
                    if ($existing->getBatchTypeCode() === self::WEANING_BATCH_TYPE) {
                        throw WeaningOrderDomainException::domainError(
                            "Ya existe un lote de destete activo llamado '{$label}'. Elegilo como lote existente o cambiá el nombre.",
                            'BATCH_NAME_IN_USE'
                        );
                    }
                }
            }

            // The paper carries the name, so the name is the key: the same rule the scan uses to
            // join a handwritten row to its destination.
            $key = Cact01SubmissionDTO::normalizeKey($label);

            foreach ($destinations as $declared) {
                if ($declared->getKey() === $key) {
                    throw WeaningOrderDomainException::domainError(
                        "Hay dos destinos que apuntan al lote '{$label}'. Uní los dos grupos en uno solo.",
                        'DUPLICATED_DESTINATION'
                    );
                }
            }

            $orderKeyByScreenKey[$destination['key']] = $key;
            $destinations[] = new WeaningOrderDestinationEntity(
                id: null,
                key: $key,
                label: $label,
                targetBatchId: $hasExisting ? (int) $destination['target_batch_id'] : null,
                newBatchName: $hasNew ? $label : null,
                isConfined: $hasNew ? $destination['is_confined'] : null,
                staysInPlace: $staysInPlace
            );
        }

        return [$destinations, $orderKeyByScreenKey];
    }

    /**
     * The category each calf is ordered to take. Only a DECLARED order keeps them; in the other
     * modes whatever the screen still holds is dropped, because the mode is the decision.
     *
     * @param array<int, array{identification: ?string, label: string, death_date: ?string, batch_id: ?int, sex: string, is_nursing: ?bool, birth_date: ?string}> $facts
     * @return array<int, array{0: int, 1: ?int}>
     *
     * @throws WeaningOrderDomainException
     */
    private function targetCategories(EmitWeaningOrderDTO $dto, array $facts): array
    {
        if ($dto->categoryMode !== TransferOrderCategoryMode::DECLARED) {
            return [];
        }

        $requested = array_values(array_filter(
            $dto->animals,
            fn (array $animal) => $animal['target_category_id'] !== null || $animal['target_subcategory_id'] !== null
        ));

        $sexOf = array_map(fn (array $fact) => $fact['sex'], $facts);
        ['targets' => $targets, 'invalid' => $invalid] = $this->categoryTargets->resolve($requested, $sexOf);

        if ($invalid > 0) {
            throw WeaningOrderDomainException::domainError(
                "{$invalid} cría(s) tienen una categoría nueva que no existe, no corresponde a su sexo o mezcla una subcategoría de otra categoría.",
                'CATEGORY_TARGET_INVALID'
            );
        }

        $this->assertWeaningStage($targets, $facts);

        return $targets;
    }

    /**
     * A weaned calf stays a calf or takes the stage right after it, never an adult category; a male
     * takes the one its castration allows (novillito if castrated, torito if entire).
     *
     * @param array<int, array{0: int, 1: ?int}> $targets
     * @param array<int, array{label: string, sex: string, is_castrated?: bool}> $facts
     *
     * @throws WeaningOrderDomainException
     */
    private function assertWeaningStage(array $targets, array $facts): void
    {
        $refused = [];

        foreach ($targets as $caravanId => [$categoryId]) {
            $category = $this->categoryRepository->findById($categoryId);
            $sex = AnimalSex::tryFrom($facts[$caravanId]['sex'] ?? '');

            if ($category === null || $sex === null) {
                continue;
            }

            $refusal = $this->transitionPolicy->weaningRefusal(
                $sex,
                $category->getCode(),
                $category->getName(),
                (bool) ($facts[$caravanId]['is_castrated'] ?? false)
            );

            if ($refusal !== null) {
                $refused[$facts[$caravanId]['label'] ?? "#{$caravanId}"] = $refusal;
            }
        }

        if ($refused !== []) {
            throw $this->calvesRefused($refused, 'CATEGORY_NOT_ALLOWED_AT_WEANING');
        }
    }

    /**
     * @param array<string, string> $orderKeyByScreenKey
     * @param array<int, array{0: int, 1: ?int}> $targetByCaravanId
     * @param array<int, array{identification: ?string, label: string, death_date: ?string, batch_id: ?int, sex: string, is_nursing: ?bool, birth_date: ?string}> $facts
     * @return WeaningOrderAnimalEntity[]
     *
     * @throws WeaningOrderDomainException
     */
    private function animals(EmitWeaningOrderDTO $dto, array $orderKeyByScreenKey, array $targetByCaravanId, array $facts): array
    {
        $caravanIds = array_values(array_unique(array_column($dto->animals, 'caravan_id')));

        if (count($caravanIds) !== count($dto->animals)) {
            throw WeaningOrderDomainException::domainError('Una cría figura dos veces en la orden.', 'DUPLICATED_ANIMAL');
        }

        $animals = [];
        foreach ($dto->animals as $animal) {
            $screenKey = $animal['destination_key'];

            // With one destination for everybody, the screen may leave the calves pointing nowhere:
            // the header names the batch they all go to.
            if ($screenKey === null && $dto->destinationMode === 'single' && count($orderKeyByScreenKey) === 1) {
                $screenKey = (string) array_key_first($orderKeyByScreenKey);
            }

            if ($screenKey !== null && !isset($orderKeyByScreenKey[$screenKey])) {
                throw WeaningOrderDomainException::domainError('Una cría apunta a un lote de destete que la orden no declara.', 'UNKNOWN_DESTINATION');
            }

            $animals[] = new WeaningOrderAnimalEntity(
                id: null,
                caravanId: $animal['caravan_id'],
                sourceBatchId: $facts[$animal['caravan_id']]['batch_id'] ?? null,
                destinationKey: $screenKey !== null ? $orderKeyByScreenKey[$screenKey] : null,
                targetCategoryId: $targetByCaravanId[$animal['caravan_id']][0] ?? null,
                targetSubcategoryId: $targetByCaravanId[$animal['caravan_id']][1] ?? null
            );
        }

        return $animals;
    }
}
