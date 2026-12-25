<?php

declare(strict_types=1);

namespace App\Application\UseCases\Batches;

use App\Application\DTOs\Batches\PassToBreedingDTO;
use App\Application\DTOs\CreateBatchDTO;
use App\Application\DTOs\TransferOrders\EmitTransferOrderDTO;
use App\Application\DTOs\TransferOrders\RegisterFieldData;
use App\Application\Services\BreedingStepReview;
use App\Application\Services\HeiferDestinationApplier;
use App\Application\Services\ReplacementHeifers;
use App\Application\UseCases\Paddocks\MoveBatchWithPlaceReviewUseCase;
use App\Application\UseCases\TransferOrders\RegisterTransferUseCase;
use App\Core\Entities\BatchEntity;
use App\Core\Entities\BreedingStepEntity;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Enums\BreedingStepAnswer;
use App\Core\Enums\BreedingStepKind;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\Exceptions\BreedingStepException;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IActivityRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\Interfaces\ICaravanLineageRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Services\BreedingStepPolicy;
use App\Core\ValueObjects\BreedingStepAnimal;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;
use Illuminate\Support\Facades\DB;

/**
 * Carries out what the user answered about the pregnant females of a Recría batch: they go to a
 * Cría batch (existing or new, with a registered transfer), the whole batch becomes Cría without
 * moving anybody, or they stay, for sale or to be decided later. All of it is saved or nothing.
 */
final class PassToBreedingUseCase
{
    private const BREEDING = 'CRIA';
    private const TYPE = 'OPERATIONAL';

    public function __construct(
        private readonly BreedingStepReview $review,
        private readonly BreedingStepPolicy $policy,
        private readonly IBreedingStepRepository $steps,
        private readonly IBatchRepository $batches,
        private readonly IBatchTypeRepository $batchTypes,
        private readonly IActivityRepository $activities,
        private readonly ICaravanLineageRepository $lineage,
        private readonly ICaravanRepository $caravans,
        private readonly ReplacementHeifers $replacement,
        private readonly HeiferDestinationApplier $heifers,
        private readonly CreateBatchUseCase $createBatch,
        private readonly RegisterTransferUseCase $transfer,
        private readonly MoveBatchWithPlaceReviewUseCase $moveToPaddock,
    ) {
    }

    /**
     * @param PlaceBatch $batch the batch with the pregnancies that can be decided (BreedingStepReview)
     * @param list<int> $calvedIds the ones that calved before it was answered
     * @return array{batch_id: int, batch_name: string, answer: string, step_id: ?int, target_batch_id: ?int, target_batch_name: ?string, passed: int, untagged_calves: int, order_code: ?string, message: string}
     *
     * @throws BreedingStepException
     */
    public function __invoke(PassToBreedingDTO $dto, PlaceBatch $batch, string $date, int $companyId, ?int $userId, ?int $serviceOrderId = null, array $calvedIds = []): array
    {
        $candidates = [];
        foreach ($this->policy->candidates($batch, $calvedIds) as $animal) {
            $candidates[$animal->id] = $animal;
        }
        if ($candidates === []) {
            throw BreedingStepException::inBatch($batch->id, 'answer', "{$batch->name} no tiene preñadas para pasar a Cría. Actualizá la pantalla.");
        }
        $answer = $dto->answer
            ?? throw BreedingStepException::inBatch($batch->id, 'answer', "Decí cómo pasan a Cría las preñadas de {$batch->name}.");

        return DB::transaction(function () use ($dto, $batch, $date, $companyId, $userId, $serviceOrderId, $candidates, $answer): array {
            $passing = $this->passing($dto, $batch, $answer, $candidates);
            $staying = array_diff_key($candidates, $passing);
            $result = ['batch_id' => $batch->id, 'batch_name' => $batch->name, 'answer' => $answer->value, 'step_id' => null, 'target_batch_id' => null, 'target_batch_name' => null, 'passed' => count($passing), 'untagged_calves' => 0, 'order_code' => null];

            if ($passing !== []) {
                $result = $this->pass($dto, $batch, $answer->kind() ?? throw new DomainException('Respuesta sin paso.'), $passing, $date, $companyId, $userId, $serviceOrderId) + $result;
            }

            $rest = $passing === [] ? $answer : $dto->rest;
            if ($staying !== []) {
                // The other answer, if there was one before, no longer holds.
                $this->steps->clearKeptForSale(array_keys($staying), $companyId);
                if ($rest === BreedingStepAnswer::FOR_SALE) {
                    $this->steps->keepForSale(array_keys($staying), $companyId, $userId);
                }
            }

            return ['message' => $this->sentence($batch, $answer, $result, $staying, $rest)] + $result;
        });
    }

    /**
     * @param array<int, PlaceAnimal> $candidates
     * @return array<int, PlaceAnimal> the ones that become Cría
     */
    private function passing(PassToBreedingDTO $dto, PlaceBatch $batch, BreedingStepAnswer $answer, array $candidates): array
    {
        if ($answer->kind() === null) {
            return [];
        }
        if ($answer === BreedingStepAnswer::WHOLE_BATCH || $dto->caravanIds === null) {
            return $candidates;
        }
        if ($dto->caravanIds === []) {
            throw BreedingStepException::inBatch($batch->id, 'caravan_ids', 'Elegí al menos una que pase a Cría.');
        }
        if (array_diff($dto->caravanIds, array_keys($candidates)) !== []) {
            throw BreedingStepException::inBatch($batch->id, 'caravan_ids', "Alguna de las elegidas ya no está preñada en {$batch->name}. Actualizá la pantalla.");
        }
        if (count($dto->caravanIds) < count($candidates) && $dto->rest === null) {
            throw BreedingStepException::inBatch($batch->id, 'rest', 'Decí qué pasa con las que no pasan a Cría.');
        }

        return array_intersect_key($candidates, array_flip($dto->caravanIds));
    }

    /**
     * @param array<int, PlaceAnimal> $passing
     * @return array<string, mixed>
     */
    private function pass(PassToBreedingDTO $dto, PlaceBatch $batch, BreedingStepKind $kind, array $passing, string $date, int $companyId, ?int $userId, ?int $serviceOrderId): array
    {
        $source = $this->batches->findById($batch->id);
        $breeding = $this->activities->findByCode(self::BREEDING);
        if ($source === null || $breeding === null) {
            throw BreedingStepException::inBatch($batch->id, 'answer', 'La empresa no tiene la actividad Cría.');
        }

        $toReplacement = array_filter($passing, BreedingStepReview::asksForReplacement(...));
        if ($toReplacement !== [] && $dto->toReplacement === null) {
            throw BreedingStepException::inBatch($batch->id, 'to_replacement', 'Decí si las que no son de Reposición quedan como futuras madres.');
        }
        $toReplacement = $dto->toReplacement === true ? $toReplacement : [];
        // Passing settles what was said before of this pregnancy.
        $this->steps->clearKeptForSale(array_keys($passing), $companyId);

        [$target, $order] = $kind->movesAnimals()
            ? $this->move($dto, $kind, $source, (int) $breeding->getId(), $passing, $toReplacement, $date, $companyId, $userId)
            : $this->changeWholeBatch($batch, $source, (int) $breeding->getId(), $toReplacement, $date, $companyId, $userId, $serviceOrderId);

        $movements = [];
        foreach ($order?->getAnimals() ?? [] as $line) {
            $movements[$line->getCaravanId()] = $line->getCaravanMovementId();
        }
        // The whole batch: everybody in it became Cría, pregnant or not.
        $animals = $kind->movesAnimals() ? $passing : array_column($batch->animals, null, 'id');
        foreach (array_diff_key($movements, $animals) as $calfId => $movementId) {
            $animals[$calfId] = null;
        }

        $step = $this->steps->save(new BreedingStepEntity(
            id: null,
            companyId: $companyId,
            kind: $kind,
            sourceBatchId: $batch->id,
            targetBatchId: (int) $target->getId(),
            steppedOn: $date,
            fromActivityId: (int) $source->getActivityId(),
            toActivityId: (int) $breeding->getId(),
            animals: array_map(static fn (int $id): BreedingStepAnimal => new BreedingStepAnimal(
                caravanId: $id,
                wasPregnant: $animals[$id]?->pregnant ?? false,
                movementId: $movements[$id] ?? null,
                becameReplacement: isset($toReplacement[$id]),
                fromCategoryId: isset($toReplacement[$id]) ? $toReplacement[$id]->categoryId : null,
                fromSubcategoryId: isset($toReplacement[$id]) ? $toReplacement[$id]->subcategoryId : null,
            ), array_keys($animals)),
            fromBatchTypeId: $source->getBatchTypeId(),
            lastMovementId: $this->steps->lastMovementId($companyId),
            serviceOrderId: $serviceOrderId,
            transferOrderId: $order?->getId(),
            recordedByUserId: $userId,
        ));

        return [
            'step_id' => $step->getId(),
            'target_batch_id' => (int) $target->getId(),
            'target_batch_name' => $target->getName(),
            'order_code' => $order?->getCode(),
            // They passed at their mother's foot and still wait for their tag.
            'untagged_calves' => count($this->caravans->untaggedLabels(array_keys($animals))),
        ];
    }

    /**
     * @param array<int, PlaceAnimal> $passing
     * @param array<int, PlaceAnimal> $toReplacement
     * @return array{0: BatchEntity, 1: TransferOrderEntity}
     */
    private function move(PassToBreedingDTO $dto, BreedingStepKind $kind, BatchEntity $source, int $activityId, array $passing, array $toReplacement, string $date, int $companyId, ?int $userId): array
    {
        $sourceId = (int) $source->getId();
        $target = $kind === BreedingStepKind::NEW_BATCH ? $this->open($dto, $source, $activityId, $userId) : $this->existing($dto, $sourceId);

        // Her calf at foot goes with her.
        $ids = array_keys($passing);
        foreach ($this->lineage->nursingPairsOf($ids) as $pair) {
            if (isset($passing[$pair['mother_id']]) && $pair['calf_batch_id'] === $sourceId) {
                $ids[] = $pair['calf_id'];
            }
        }
        $ids = array_values(array_unique($ids));

        $category = $toReplacement !== [] ? $this->replacement->category() : null;
        $order = ($this->transfer)(
            new EmitTransferOrderDTO(
                companyId: $companyId,
                requestedByUserId: $userId,
                sourceBatchId: $sourceId,
                destinationActivityId: $activityId,
                destinationMode: TransferOrderEntity::MODE_SINGLE,
                movementDate: $date,
                responsable: null,
                observations: 'Pasan de Recría a Cría preñadas.',
                destinations: [['key' => 'breeding', 'label' => $target->getName(), 'target_batch_id' => (int) $target->getId(), 'new_batch_name' => null, 'new_batch_type_id' => null, 'is_confined' => null]],
                animals: array_map(static fn (int $id): array => ['caravan_id' => $id, 'destination_key' => 'breeding'], $ids),
                issue: true
            ),
            $category !== null
                ? array_map(static fn (): RegisterFieldData => new RegisterFieldData(categoryId: $category['category_id'], subcategoryId: $category['subcategory_id']), $toReplacement)
                : []
        )['order'];

        // Placed once they are in it: an empty batch arriving where the bulls are would be asked
        // about, and one of pregnant females has nothing to be asked.
        $paddockId = $source->getCurrentPaddock()['id'] ?? null;
        if ($kind === BreedingStepKind::NEW_BATCH && $paddockId !== null) {
            ($this->moveToPaddock)((int) $target->getId(), (int) $paddockId, $date, $companyId, $userId, PaddockStaySource::BATCH_CREATED, null, []);
        }

        return [$target, $order];
    }

    private function existing(PassToBreedingDTO $dto, int $sourceId): BatchEntity
    {
        $target = $dto->targetBatchId !== null ? $this->batches->findById($dto->targetBatchId) : null;
        if ($target === null || !$this->policy->canReceive($target, $sourceId)) {
            throw BreedingStepException::inBatch($sourceId, 'target_batch_id', 'Elegí un lote de Cría propio y abierto.');
        }

        return $target;
    }

    private function open(PassToBreedingDTO $dto, BatchEntity $source, int $activityId, ?int $userId): BatchEntity
    {
        if ($dto->newBatchName === null) {
            throw BreedingStepException::inBatch((int) $source->getId(), 'new_batch_name', 'Poné el nombre del lote nuevo.');
        }

        return ($this->createBatch)(new CreateBatchDTO(
            name: $dto->newBatchName,
            activityId: $activityId,
            batchTypeId: $this->type(),
            isConfined: $source->isConfined(),
            userId: $userId
        ));
    }

    /**
     * @param array<int, PlaceAnimal> $toReplacement
     * @return array{0: BatchEntity, 1: null}
     */
    private function changeWholeBatch(PlaceBatch $batch, BatchEntity $source, int $activityId, array $toReplacement, string $date, int $companyId, ?int $userId, ?int $serviceOrderId): array
    {
        $problem = $this->policy->wholeBatchProblem($batch);
        if ($problem !== null) {
            throw BreedingStepException::inBatch($batch->id, 'answer', "No puede pasar todo el lote a Cría. {$problem}");
        }

        if ($toReplacement !== []) {
            $this->heifers->toReplacement(
                $batch->id,
                array_keys($toReplacement),
                $date,
                $companyId,
                $userId,
                $serviceOrderId !== null ? CategoryChangeSource::SERVICE_ORDER : CategoryChangeSource::MANUAL,
                $serviceOrderId
            );
        }
        $this->batches->changeActivity($batch->id, $activityId, $this->type());

        return [$source, null];
    }

    /** «Operativo»: receives any category, so nobody in the batch is left out of its type. */
    private function type(): int
    {
        return (int) ($this->batchTypes->findByCode(self::TYPE)?->getId() ?? throw new DomainException('El catálogo no tiene el tipo de lote «Operativo».'));
    }

    /**
     * @param array<string, mixed> $result
     * @param array<int, PlaceAnimal> $stayingFemales
     */
    private function sentence(PlaceBatch $batch, BreedingStepAnswer $answer, array $result, array $stayingFemales, ?BreedingStepAnswer $rest): string
    {
        $passed = (int) $result['passed'];
        $staying = count(array_filter($stayingFemales, static fn (PlaceAnimal $a): bool => $a->pregnant));
        $calved = count($stayingFemales) - $staying;
        $parts = [];
        if ($answer === BreedingStepAnswer::WHOLE_BATCH) {
            $parts[] = "{$batch->name} pasó a Cría.";
        } elseif ($passed > 0) {
            $parts[] = ($passed === 1 ? '1 pasó' : "{$passed} pasaron") . " de {$batch->name} a {$result['target_batch_name']}, en Cría.";
        }
        $untagged = (int) $result['untagged_calves'];
        if ($untagged > 0) {
            $parts[] = $untagged === 1 ? '1 cría sigue sin caravana.' : "{$untagged} crías siguen sin caravana.";
        }
        if ($staying > 0) {
            $stay = $staying === 1 ? '1 preñada queda' : "{$staying} preñadas quedan";
            $parts[] = $rest === BreedingStepAnswer::FOR_SALE ? "{$stay} en {$batch->name} para venta." : "{$stay} en {$batch->name}, a decidir.";
        }
        if ($calved > 0) {
            // «Para venta» is said of a pregnancy: the ones that calved stay in the notice.
            $parts[] = ($calved === 1 ? '1 parida sigue' : "{$calved} paridas siguen") . " en {$batch->name}: el aviso queda hasta que pasen a Cría o salgan.";
        }

        return implode(' ', $parts);
    }
}
