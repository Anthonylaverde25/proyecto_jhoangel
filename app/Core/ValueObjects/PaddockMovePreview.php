<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockEntity;

/**
 * What a move will do, before it is written: the stay that closes, the paddock it enters (null =
 * taken out of every paddock), who it will share the place with, and the warnings. The screen and
 * the AI "review" mode show the same thing.
 */
final readonly class PaddockMovePreview
{
    /**
     * @param list<PaddockBatch> $sharesWith batches already in the target paddock
     * @param list<string> $warnings informative: they never stop the move
     */
    public function __construct(
        public PaddockBatch $batch,
        public ?BatchPaddockStayEntity $from,
        public ?PaddockEntity $to,
        public string $date,
        public array $sharesWith,
        public array $warnings,
    ) {
    }
}
