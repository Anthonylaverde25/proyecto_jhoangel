<?php

declare(strict_types=1);

namespace App\Application\UseCases\Batches;

use App\Application\DTOs\Batches\PassHeifersToGrowingDTO;
use App\Application\DTOs\CreateBatchDTO;
use App\Application\DTOs\TransferOrders\EmitTransferOrderDTO;
use App\Application\DTOs\TransferOrders\RegisterFieldData;
use App\Application\Services\PlaceBatchReader;
use App\Application\Services\ReplacementHeifers;
use App\Application\UseCases\TransferOrders\RegisterTransferUseCase;
use App\Core\Entities\BatchEntity;
use App\Core\Enums\HeiferDestination;
use App\Core\Exceptions\PassToGrowingException;
use App\Core\Interfaces\IActivityRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Services\HeiferDestinationPolicy;
use Illuminate\Support\Facades\DB;

/**
 * «Pasar a Recría»: heifers of a fattening batch that are going to a service change of batch before
 * it, in the same paddock. It is a registered transfer Invernada → Recría with its order and its
 * movements; the answer about what they are for picks the type of the new batch and their category.
 * The transfer, the new batch, its paddock and the category are saved together or not at all.
 */
final class PassHeifersToGrowingUseCase
{
    private const GROWING = 'RECRIA';
    private const FATTENING = 'INVERNADA';
    private const COMMERCIAL_TYPE = 'GROWING_HEIFERS';

    public function __construct(
        private readonly IBatchRepository $batches,
        private readonly IActivityRepository $activities,
        private readonly IBatchTypeRepository $batchTypes,
        private readonly PlaceBatchReader $placeBatches,
        private readonly ReplacementHeifers $replacement,
        private readonly CreateBatchUseCase $createBatch,
        private readonly RegisterTransferUseCase $transfer,
    ) {
    }

    /** @return array{batch_id: int, batch_name: string, created: bool, moved: int, order_code: string, message: string} */
    public function __invoke(PassHeifersToGrowingDTO $dto): array
    {
        $source = $this->batches->findById($dto->sourceBatchId);
        if ($source === null || !$source->isActive() || $source->getActivityCode() !== self::FATTENING) {
            throw PassToGrowingException::on('caravan_ids', 'El lote de origen tiene que ser un lote abierto de Invernada.');
        }
        $caravanIds = array_values(array_unique($dto->caravanIds));
        $this->assertHeifers($source, $caravanIds, $dto->companyId);

        $growing = $this->activities->findByCode(self::GROWING);
        if ($growing === null) {
            throw PassToGrowingException::on('target_batch_id', 'La empresa no tiene la actividad Recría.');
        }
        $target = $dto->targetBatchId !== null ? $this->target($dto->targetBatchId, $source) : null;

        return DB::transaction(function () use ($dto, $source, $caravanIds, $growing, $target): array {
            $batch = $target ?? $this->open($dto, $source, (int) $growing->getId());
            $result = ($this->transfer)(
                new EmitTransferOrderDTO(
                    companyId: $dto->companyId,
                    requestedByUserId: $dto->userId,
                    sourceBatchId: $dto->sourceBatchId,
                    destinationActivityId: (int) $growing->getId(),
                    destinationMode: 'single',
                    movementDate: $dto->date,
                    responsable: null,
                    observations: 'Pasan de Invernada a Recría para entrar a servicio.',
                    destinations: [['key' => 'growing', 'label' => $batch->getName(), 'target_batch_id' => (int) $batch->getId(), 'new_batch_name' => null, 'new_batch_type_id' => null, 'is_confined' => null]],
                    animals: array_map(static fn (int $id): array => ['caravan_id' => $id, 'destination_key' => 'growing'], $caravanIds),
                    issue: true
                ),
                $this->newCategory($dto, $caravanIds)
            );
            $moved = count($caravanIds);

            return [
                'batch_id' => (int) $batch->getId(),
                'batch_name' => $batch->getName(),
                'created' => $target === null,
                'moved' => $moved,
                'order_code' => $result['order']->getCode(),
                'message' => ($moved === 1 ? '1 vaquillona pasó' : "{$moved} vaquillonas pasaron") . " de {$source->getName()} a {$batch->getName()}.",
            ];
        });
    }

    /** @param list<int> $caravanIds */
    private function assertHeifers(BatchEntity $source, array $caravanIds, int $companyId): void
    {
        $animals = [];
        foreach ($this->placeBatches->read([(int) $source->getId()], [], $companyId)[0]->animals as $animal) {
            $animals[$animal->id] = $animal;
        }
        $wrong = [];
        foreach ($caravanIds as $id) {
            $animal = $animals[$id] ?? null;
            if ($animal === null) {
                throw PassToGrowingException::on('caravan_ids', "Alguna de las elegidas ya no está en {$source->getName()}. Actualizá la pantalla.");
            }
            if ($animal->categoryCode !== HeiferDestinationPolicy::HEIFER || $animal->pregnant) {
                $wrong[] = $animal->tag;
            }
        }
        if ($wrong !== []) {
            throw PassToGrowingException::on('caravan_ids', 'Acá sólo pasan vaquillonas vacías: ' . implode(', ', array_slice($wrong, 0, 5)) . '.');
        }
    }

    private function target(int $batchId, BatchEntity $source): BatchEntity
    {
        $target = $this->batches->findById($batchId);
        if ($target === null || !$target->isActive() || $target->getActivityCode() !== self::GROWING) {
            throw PassToGrowingException::on('target_batch_id', 'Elegí un lote abierto de Recría.');
        }
        if (($target->getCurrentPaddock()['id'] ?? null) !== ($source->getCurrentPaddock()['id'] ?? null)) {
            throw PassToGrowingException::on('target_batch_id', "{$target->getName()} está en otro potrero: para pasarlas ahí usá la transferencia entre lotes.");
        }

        return $target;
    }

    private function open(PassHeifersToGrowingDTO $dto, BatchEntity $source, int $activityId): BatchEntity
    {
        $type = $this->batchTypes->findByCode($dto->destination === HeiferDestination::REPLACEMENT ? HeiferDestinationPolicy::REPLACEMENT_TYPE : self::COMMERCIAL_TYPE);
        if ($type === null) {
            throw PassToGrowingException::on('new_batch.name', 'El catálogo no tiene el tipo de lote para estas vaquillonas.');
        }

        return ($this->createBatch)(new CreateBatchDTO(
            name: (string) $dto->newBatchName,
            activityId: $activityId,
            batchTypeId: $type->getId(),
            isConfined: $dto->newBatchIsConfined,
            paddockId: $source->getCurrentPaddock()['id'] ?? null,
            paddockDate: $dto->date,
            userId: $dto->userId
        ));
    }

    /**
     * @param list<int> $caravanIds
     * @return array<int, RegisterFieldData>
     */
    private function newCategory(PassHeifersToGrowingDTO $dto, array $caravanIds): array
    {
        if ($dto->destination !== HeiferDestination::REPLACEMENT) {
            return [];
        }
        ['category_id' => $categoryId, 'subcategory_id' => $subcategoryId] = $this->replacement->category();

        return array_fill_keys($caravanIds, new RegisterFieldData(categoryId: $categoryId, subcategoryId: $subcategoryId));
    }
}
