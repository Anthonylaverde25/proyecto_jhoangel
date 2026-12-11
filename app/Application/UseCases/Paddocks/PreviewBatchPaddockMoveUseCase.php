<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\ValueObjects\PaddockMovePreview;

/** What moving a batch will do, without writing it: the confirmation and the AI review mode show it. */
final class PreviewBatchPaddockMoveUseCase
{
    public function __construct(
        private readonly PaddockMovePlanner $planner,
    ) {
    }

    public function __invoke(int $batchId, ?int $paddockId, string $date, int $companyId, ?int $joinOrderId = null): PaddockMovePreview
    {
        return $this->planner->plan($batchId, $paddockId, $date, $companyId, [], $joinOrderId);
    }
}
