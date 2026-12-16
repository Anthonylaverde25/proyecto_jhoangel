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
        public readonly MoveBatchToPaddockUseCase $move,
        public readonly PreviewPaddockRotationUseCase $previewRotation,
        public readonly RotatePaddockUseCase $rotate,
        public readonly ReviewPaddockMovePlaceUseCase $reviewPlace,
        public readonly MoveBatchWithPlaceReviewUseCase $moveReviewed,
        public readonly RotatePaddockWithPlaceReviewUseCase $rotateReviewed,
        public readonly PreviewBringBatchesToPaddockUseCase $previewBring,
        public readonly BringBatchesToPaddockUseCase $bring,
        public readonly GetPaddockOccupancyUseCase $occupancy,
        public readonly GetBatchPaddockHistoryUseCase $batchHistory,
        public readonly GetPaddockHistoryUseCase $paddockHistory,
    ) {
    }
}
