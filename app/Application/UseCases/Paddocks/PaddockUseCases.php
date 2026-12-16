<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

final class PaddockUseCases
{
    public function __construct(
        public readonly ListPaddocksUseCase $list,
        public readonly CreatePaddockUseCase $create,
        public readonly UpdatePaddockUseCase $update,
        public readonly SetPaddockActiveUseCase $setActive,
        public readonly PreviewBatchPaddockMoveUseCase $previewMove,
        public readonly PreviewPaddockRotationUseCase $previewRotation,
        public readonly ReviewPaddockMovePlaceUseCase $reviewPlace,
        public readonly MoveBatchWithPlaceReviewUseCase $move,
        public readonly RotatePaddockWithPlaceReviewUseCase $rotate,
        public readonly PreviewBringBatchesToPaddockUseCase $previewBring,
        public readonly BringBatchesToPaddockUseCase $bring,
        public readonly GetPaddockOccupancyUseCase $occupancy,
        public readonly GetBatchPaddockHistoryUseCase $batchHistory,
        public readonly GetPaddockHistoryUseCase $paddockHistory,
    ) {
    }
}
