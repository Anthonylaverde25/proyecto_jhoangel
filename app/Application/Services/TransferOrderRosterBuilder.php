<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\Cact01\Cact01SubmissionDTO;
use App\Application\DTOs\TransferOrders\EmitTransferOrderDTO;
use App\Core\Entities\BatchEntity;
use App\Core\Entities\TransferOrderAnimalEntity;
use App\Core\Entities\TransferOrderDestinationEntity;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\TransferOrderCategoryMode;
use App\Core\Exceptions\TransferOrderDomainException;
use App\Core\Interfaces\IActivityRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Interfaces\ICaravanCastrationRepository;
use App\Core\Interfaces\ICaravanDeathRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ITransferOrderRepository;
use App\Core\Services\BatchCategoryFit;

/**
 * Turns what the transfer screen decided into the destinations and the roll of an order, and
 * checks what an ORDER needs — which is less than what an execution needs.
 *
 * Animals may be left without a batch (it is decided at the chute), and a batch to be created
 * may leave its type or management system for the scan to ask. What cannot be left open is where
 * the animals come from, which stage they go to, and that every batch named lives there.
 *
 * Used by creating, by rewriting a draft and by issuing it, so the three agree on what a valid
 * order is.
 */
final class TransferOrderRosterBuilder
{
    public function __construct(
        private readonly ITransferOrderRepository $repository,
        private readonly IBatchRepository $batchRepository,
        private readonly IActivityRepository $activityRepository,
        private readonly IBatchTypeRepository $batchTypeRepository,
        private readonly CategoryTargetValidator $categoryTargets,
        private readonly OpenOrderCommitmentChecker $commitments,
        private readonly ICaravanRepository $caravans,
        private readonly ICaravanDeathRepository $deaths,
        private readonly CategoryChangeGuard $categoryGuard,
        private readonly IAnimalCategoryRepository $categoryRepository,
        private readonly ICaravanCastrationRepository $castrations,
        private readonly UntaggedCalfTravel $untaggedCalves
    ) {
    }

    /**
     * @throws TransferOrderDomainException
     */
    public function sourceBatch(int $sourceBatchId): BatchEntity
    {
        $batch = $this->batchRepository->findById($sourceBatchId);

        if ($batch === null || !$batch->isActive()) {
            throw TransferOrderDomainException::domainError('El lote de origen no existe o está cerrado.', 'SOURCE_BATCH_NOT_FOUND');
        }

        return $batch;
    }

    /**
     * @param bool $checkCategoryFit false for a registered movement: its new category travels with
     *                               the chute data and the batch is checked against it when recorded
     * @return array{0: TransferOrderDestinationEntity[], 1: TransferOrderAnimalEntity[]}
     *
     * @throws TransferOrderDomainException
     */
    public function build(EmitTransferOrderDTO $dto, BatchEntity $sourceBatch, bool $checkCategoryFit = true): array
    {
        $activityName = null;
        foreach ($this->activityRepository->findAll() as $activity) {
            if ((int) $activity->getId() === $dto->destinationActivityId) {
                $activityName = $activity->getName();
                break;
            }
        }

        if ($activityName === null) {
            throw TransferOrderDomainException::domainError('Declará la actividad de destino del movimiento.', 'DESTINATION_ACTIVITY_NOT_FOUND');
        }

        [$destinations, $orderKeyByScreenKey] = $this->destinations($dto, (int) $sourceBatch->getId(), $activityName);
        $animals = $this->animals($dto, $orderKeyByScreenKey, $this->targetCategories($dto));

        $this->assertInSourceBatch(
            array_map(fn (TransferOrderAnimalEntity $a) => $a->getCaravanId(), $animals),
            $dto->companyId,
            (int) $sourceBatch->getId(),
            $sourceBatch->getName()
        );

        $this->assertAlive(array_map(fn (TransferOrderAnimalEntity $a) => $a->getCaravanId(), $animals));
        $this->assertUntaggedGoWithMother($destinations, $animals);

        if ($checkCategoryFit && $dto->categoryMode !== TransferOrderCategoryMode::AT_CHUTE) {
            $this->assertDestinationsTakeTheAnimals($destinations, $animals, $dto->companyId);
        }

        return [$destinations, $animals];
    }

    /** Which batch types receive which categories, for the company's catalog. */
    public function categoryFit(int $companyId): BatchCategoryFit
    {
        return new BatchCategoryFit($this->batchTypeRepository->findAllActiveWithAcceptedCategories());
    }

    /**
     * Every animal goes to a batch whose type receives the category it will have: the one the
     * order declares, or its own when it keeps it. A batch to be created is checked by the type
     * it declares. The screen already filters the batches; this is what makes the rule hold for
     * any client of the API. An order that decides the category at the chute is checked when it
     * is executed, once the category is known.
     *
     * @param TransferOrderDestinationEntity[] $destinations
     * @param TransferOrderAnimalEntity[] $animals
     *
     * @throws TransferOrderDomainException
     */
    private function assertDestinationsTakeTheAnimals(array $destinations, array $animals, int $companyId): void
    {
        /** @var array<string, array{0: ?int, 1: string}> $typeByKey destination key => [batch type id, batch name] */
        $typeByKey = [];
        foreach ($destinations as $destination) {
            $typeByKey[$destination->getKey()] = $destination->isNewBatch()
                ? [$destination->getNewBatchTypeId(), $destination->getLabel()]
                : [$this->batchRepository->findById((int) $destination->getTargetBatchId())?->getBatchTypeId(), $destination->getLabel()];
        }

        $fit = null;
        $refused = [];

        foreach ($animals as $animal) {
            [$batchTypeId, $batchName] = $typeByKey[$animal->getDestinationKey() ?? ''] ?? [null, ''];

            if ($batchTypeId === null) {
                continue;
            }

            $caravan = $this->caravans->findById($animal->getCaravanId());

            [$categoryId, $subcategoryId] = $animal->hasTargetCategory()
                ? [(int) $animal->getTargetCategoryId(), $animal->getTargetSubcategoryId()]
                : [$caravan?->getCategoryId(), $caravan?->getSubcategoryId()];

            if ($caravan === null || $categoryId === null) {
                continue;
            }

            $fit ??= $this->categoryFit($companyId);

            if (!$fit->accepts($batchTypeId, $categoryId, $subcategoryId, $caravan->getSex())) {
                $refused[] = "{$caravan->label()}: el lote '{$batchName}' es de {$fit->typeName($batchTypeId)}, que no recibe "
                    . (new CategoryPairNamer($this->categoryRepository))->name($categoryId, $subcategoryId, $caravan->getSex());
            }
        }

        if ($refused !== []) {
            throw TransferOrderDomainException::domainError(implode('. ', $refused) . '.', 'BATCH_DOES_NOT_TAKE_CATEGORY');
        }
    }

    /**
     * @param int[] $caravanIds
     *
     * @throws TransferOrderDomainException
     */
    private function assertAlive(array $caravanIds): void
    {
        $dead = $this->deaths->deathDates($caravanIds);

        if ($dead !== []) {
            throw TransferOrderDomainException::domainError(
                count($dead) . ' animal(es) de la orden están registrados como muertos: no se trasladan.',
                'ALREADY_DEAD'
            );
        }

    }

    /**
     * A calf without tag goes where its mother goes: parted from her, only its tag tells it apart.
     *
     * @param TransferOrderDestinationEntity[] $destinations
     * @param TransferOrderAnimalEntity[] $animals
     *
     * @throws TransferOrderDomainException
     */
    private function assertUntaggedGoWithMother(array $destinations, array $animals): void
    {
        $placeByKey = [];
        foreach ($destinations as $destination) {
            $placeByKey[$destination->getKey()] = $destination->getTargetBatchId() !== null
                ? MotherCalfSeparation::batch($destination->getTargetBatchId())
                : "new:{$destination->getKey()}";
        }

        $places = [];
        foreach ($animals as $animal) {
            $places[$animal->getCaravanId()] = $placeByKey[$animal->getDestinationKey() ?? ''] ?? 'undecided';
        }

        $refusal = $this->untaggedCalves->refusal($places);

        if ($refusal !== null) {
            throw TransferOrderDomainException::domainError($refusal, 'UNTAGGED_ANIMAL');
        }
    }

    /**
     * @param int[] $caravanIds
     *
     * @throws TransferOrderDomainException
     */
    public function assertInSourceBatch(array $caravanIds, int $companyId, int $sourceBatchId, string $sourceBatchName): void
    {
        $batchOf = $this->repository->currentBatchOfCaravans($caravanIds, $companyId);
        $outside = array_filter($caravanIds, fn (int $id) => ($batchOf[$id] ?? null) !== $sourceBatchId);

        if ($outside !== []) {
            throw TransferOrderDomainException::domainError(
                count($outside) . " animal(es) de la orden ya no están en el lote '{$sourceBatchName}'. Actualizá la pantalla.",
                'NOT_IN_SOURCE_BATCH'
            );
        }
    }

    /**
     * An issued order commits animals. Two open orders over the same animal would be two
     * different answers to where it goes — and that includes a weaning order holding a calf.
     * Checked when an order is issued, never for a draft.
     *
     * @param int[] $caravanIds
     *
     * @throws TransferOrderDomainException
     */
    public function assertNotCommitted(array $caravanIds, int $companyId): void
    {
        $committed = $this->commitments->committed($caravanIds, $companyId);

        if ($committed !== []) {
            throw TransferOrderDomainException::domainError(OpenOrderCommitmentChecker::message($committed), 'ANIMAL_IN_OPEN_ORDER');
        }
    }

    /**
     * @return array{0: TransferOrderDestinationEntity[], 1: array<string, string>}
     *
     * @throws TransferOrderDomainException
     */
    private function destinations(EmitTransferOrderDTO $dto, int $sourceBatchId, string $activityName): array
    {
        $destinations = [];
        $orderKeyByScreenKey = [];

        foreach ($dto->destinations as $destination) {
            $hasExisting = $destination['target_batch_id'] !== null;
            $hasNew = $destination['new_batch_name'] !== null;

            if ($hasExisting === $hasNew) {
                throw TransferOrderDomainException::domainError(
                    'Cada destino es un lote existente o uno nuevo con nombre, nunca los dos ni ninguno.',
                    'INVALID_DESTINATION'
                );
            }

            if ($hasExisting) {
                $batch = $this->batchRepository->findById((int) $destination['target_batch_id']);

                if ($batch === null || !$batch->isActive()) {
                    throw TransferOrderDomainException::domainError('Uno de los lotes de destino no existe o está cerrado.', 'BATCH_NOT_FOUND');
                }

                if ((int) $batch->getId() === $sourceBatchId) {
                    throw TransferOrderDomainException::domainError("El destino '{$batch->getName()}' es el mismo lote de origen.", 'SAME_BATCH');
                }

                if ((int) $batch->getActivityId() !== $dto->destinationActivityId) {
                    throw TransferOrderDomainException::domainError(
                        "El lote '{$batch->getName()}' no es de {$activityName}, la actividad de destino declarada.",
                        'DESTINATION_ACTIVITY_MISMATCH'
                    );
                }

                $label = $batch->getName();
            } else {
                $label = (string) $destination['new_batch_name'];

                if ($this->batchRepository->findActiveByName($label) !== null) {
                    throw TransferOrderDomainException::domainError(
                        "Ya existe un lote activo llamado '{$label}'. Elegilo como lote existente o cambiá el nombre.",
                        'BATCH_NAME_IN_USE'
                    );
                }

                if ($destination['new_batch_type_id'] !== null
                    && $this->batchTypeRepository->findById($destination['new_batch_type_id']) === null) {
                    throw TransferOrderDomainException::domainError("El tipo de lote de '{$label}' no existe.", 'BATCH_TYPE_NOT_FOUND');
                }
            }

            // The paper carries the name, so the name is the key: the same rule the scan uses to
            // join a handwritten row to its destination.
            $key = Cact01SubmissionDTO::normalizeKey($label);

            foreach ($destinations as $declared) {
                if ($declared->getKey() === $key) {
                    throw TransferOrderDomainException::domainError(
                        "Hay dos destinos que apuntan al lote '{$label}'. Uní los dos grupos en uno solo.",
                        'DUPLICATED_DESTINATION'
                    );
                }
            }

            $orderKeyByScreenKey[$destination['key']] = $key;
            $destinations[] = new TransferOrderDestinationEntity(
                id: null,
                key: $key,
                label: $label,
                targetBatchId: $hasExisting ? (int) $destination['target_batch_id'] : null,
                newBatchName: $hasNew ? $label : null,
                newBatchTypeId: $hasNew ? $destination['new_batch_type_id'] : null,
                isConfined: $hasNew ? $destination['is_confined'] : null
            );
        }

        return [$destinations, $orderKeyByScreenKey];
    }

    /**
     * The category each animal is ordered to take, checked against the catalog and its sex.
     *
     * Only a DECLARED order keeps them. In the other modes whatever the screen still holds (a
     * mode switched back, say) is dropped here instead of rejected: the mode is the decision, and
     * the leftovers never reach paper.
     *
     * @return array<int, array{0: int, 1: ?int}> caravan id => [category id, subcategory id]
     *
     * @throws TransferOrderDomainException
     */
    private function targetCategories(EmitTransferOrderDTO $dto): array
    {
        if ($dto->categoryMode !== TransferOrderCategoryMode::DECLARED) {
            return [];
        }

        $requested = array_filter(
            $dto->animals,
            fn (array $animal) => ($animal['target_category_id'] ?? null) !== null || ($animal['target_subcategory_id'] ?? null) !== null
        );

        if ($requested === []) {
            return [];
        }

        $sexOf = $this->repository->sexOfCaravans(array_column($requested, 'caravan_id'), $dto->companyId);
        ['targets' => $targets, 'invalid' => $invalid] = $this->categoryTargets->resolve(array_values($requested), $sexOf);

        if ($invalid > 0) {
            throw TransferOrderDomainException::domainError(
                "{$invalid} animal(es) tienen una categoría nueva que no existe, no corresponde a su sexo o mezcla una subcategoría de otra categoría.",
                'CATEGORY_TARGET_INVALID'
            );
        }

        $this->assertTargetsAllowed($targets, $dto->movementDate);

        return $targets;
    }

    /**
     * Each declared category obeys, already when the order is issued, the rules its execution
     * will apply: those of the animal's card for a management decision on the day of the movement
     * (sex, castration, calving, never back in age, not before a later change, a bull working in a
     * service stays a bull). An order that could only fail at the chute is never issued.
     *
     * @param array<int, array{0: int, 1: ?int}> $targets caravan id => [category id, subcategory id]
     *
     * @throws TransferOrderDomainException
     */
    private function assertTargetsAllowed(array $targets, string $movementDate): void
    {
        if ($targets === []) {
            return;
        }

        $serviceBulls = $this->castrations->activeServiceBulls(array_keys($targets));
        $refused = [];

        foreach ($targets as $caravanId => [$categoryId]) {
            $caravan = $this->caravans->findById($caravanId);
            $category = $this->categoryRepository->findById($categoryId);

            if ($caravan === null || $category === null || $caravan->getCategoryId() === $categoryId) {
                continue;
            }

            $refusal = $this->categoryGuard->refusal(
                $caravan,
                $category,
                CategoryChangeCause::MANAGEMENT_DECISION,
                substr($movementDate, 0, 10),
                $serviceBulls[$caravanId] ?? null
            );

            if ($refusal !== null) {
                $refused[] = "{$caravan->label()}: {$refusal}";
            }
        }

        if ($refused !== []) {
            throw TransferOrderDomainException::domainError(
                implode('. ', $refused) . '.',
                'CATEGORY_TARGET_REFUSED'
            );
        }
    }

    /**
     * @param array<string, string> $orderKeyByScreenKey
     * @param array<int, array{0: int, 1: ?int}> $targetByCaravanId
     * @return TransferOrderAnimalEntity[]
     *
     * @throws TransferOrderDomainException
     */
    private function animals(EmitTransferOrderDTO $dto, array $orderKeyByScreenKey, array $targetByCaravanId): array
    {
        $caravanIds = array_values(array_unique(array_column($dto->animals, 'caravan_id')));

        if (count($caravanIds) !== count($dto->animals)) {
            throw TransferOrderDomainException::domainError('Un animal figura dos veces en la orden.', 'DUPLICATED_ANIMAL');
        }

        $animals = [];
        foreach ($dto->animals as $animal) {
            $screenKey = $animal['destination_key'];

            if ($screenKey !== null && !isset($orderKeyByScreenKey[$screenKey])) {
                throw TransferOrderDomainException::domainError('Un animal apunta a un destino que la orden no declara.', 'UNKNOWN_DESTINATION');
            }

            $animals[] = new TransferOrderAnimalEntity(
                id: null,
                caravanId: $animal['caravan_id'],
                destinationKey: $screenKey !== null ? $orderKeyByScreenKey[$screenKey] : null,
                targetCategoryId: $targetByCaravanId[$animal['caravan_id']][0] ?? null,
                targetSubcategoryId: $targetByCaravanId[$animal['caravan_id']][1] ?? null
            );
        }

        return $animals;
    }
}
