<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

final class CaravanUseCases
{
    public function __construct(
        public readonly ListCaravansUseCase $list,
        public readonly GetCaravanUseCase $show,
        public readonly UpsertCaravanUseCase $upsert,
        public readonly ImportCaravansUseCase $import,
        public readonly ListCaravanMovementsUseCase $movements,
        public readonly BulkCreateCaravansUseCase $bulk,
        public readonly RecordCaravanWeightUseCase $recordWeight,
        public readonly ListCaravanWeightsUseCase $listWeights,
        public readonly BulkRecordCaravanWeightUseCase $bulkRecordWeights,
        public readonly ListGestatingCaravansByBatchUseCase $listGestatingByBatch,
        public readonly UpdateBreedingEligibilityUseCase $updateBreedingEligibility,
        public readonly GetCaravanDatasheetUseCase $datasheet,
    ) {
    }
}
