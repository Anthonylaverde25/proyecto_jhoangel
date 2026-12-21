<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Application\DTOs\RegisterBatchWeighingDTO;
use App\Application\Services\GroupWeighingRecorder;
use App\Application\Services\GroupWeighingReview;
use App\Core\Entities\BatchEntity;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IBatchOverviewRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Services\GroupWeightImputation;
use App\Core\ValueObjects\CategoryAverageWeighing;
use App\Core\ValueObjects\PaddockCategoryWeight;

/**
 * A batch weighing checked and written nowhere, for an AI channel to show before the user says yes:
 * each category (calves per sex) with its average now and the one it would receive, what keeps its
 * weights, and what looks odd against the history. The same weighing twice is refused: a message
 * sent again must not weigh the batch again.
 */
final class PreviewBatchWeighingUseCase
{
    public function __construct(
        private readonly IBatchRepository $batches,
        private readonly ICaravanRepository $caravans,
        private readonly IBatchOverviewRepository $overview,
        private readonly GroupWeightImputation $imputation,
        private readonly GroupWeighingRecorder $recorder,
        private readonly GroupWeighingReview $review,
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, untouched: list<array<string, mixed>>, warnings: list<string>}
     *
     * @throws WeighingOrderDomainException
     */
    public function __invoke(RegisterBatchWeighingDTO $dto): array
    {
        // The company scope of the model applies here: another company's batch is not found.
        $batch = $this->batches->findById($dto->batchId)
            ?? throw WeighingOrderDomainException::domainError('El lote no existe.', 'BATCH_NOT_FOUND');
        if ($batch->isExternal()) {
            throw WeighingOrderDomainException::domainError("{$batch->getName()} es un lote externo: se pesan los lotes propios.", 'EXTERNAL_BATCH');
        }

        $date = $this->recorder->date($dto->weighingDate)->format('Y-m-d');
        $today = $this->today($batch);
        $names = [];
        foreach ($today as $row) {
            $names[$row->categoryId ?? 0] = $row->name;
        }

        // Bulls out on a service stay in this batch but are not here to be weighed.
        $animals = $this->caravans->findResidentAnimalsByBatch($dto->batchId);
        $this->imputation->impute($dto->measure, $animals, array_filter($names));

        $review = $this->review->review(
            array_values(array_map(static fn (CategoryAverageWeighing $a): CategoryAverageWeighing => new CategoryAverageWeighing(
                $a->categoryId,
                $a->headCount,
                $a->averageWeight,
                $names[$a->categoryId ?? 0] ?? null,
                $dto->batchId,
                $batch->getName(),
                sex: $a->sex,
            ), $dto->measure->averagesByCategory())),
            $today,
            array_map(static fn (array $animal): array => ['batchId' => $dto->batchId, ...$animal], $animals),
            $date,
        );

        if ($review['already_recorded']) {
            throw WeighingOrderDomainException::domainError(
                "Esa pesada de {$batch->getName()} ya está registrada: mismo día y mismos promedios.",
                'WEIGHING_ALREADY_RECORDED'
            );
        }
        unset($review['already_recorded']);

        return $review;
    }

    /**
     * The batch's rows as a weighing is written down: a category of both sexes, one row per sex.
     *
     * @return list<PaddockCategoryWeight>
     */
    private function today(BatchEntity $batch): array
    {
        $rows = [];
        foreach ($this->overview->categoryComposition((int) $batch->getId()) as $category) {
            foreach ($category['sexes'] ?? [$category] as $part) {
                $rows[] = new PaddockCategoryWeight(
                    $category['category_id'],
                    $category['name'],
                    $part['count'],
                    $part['weighed_count'],
                    $part['average_weight'],
                    $batch->getId(),
                    $batch->getName(),
                    $part['sex'] ?? null,
                    $part['total_weight'],
                );
            }
        }

        return $rows;
    }
}
