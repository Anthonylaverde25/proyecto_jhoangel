<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Core\ValueObjects\BoundaryWarning;
use App\Core\ValueObjects\PaddockBoundaryView;

/** A saved outline and what it warns about (nothing of it blocks the save). */
final readonly class PaddockBoundaryDrawing
{
    /** @param list<BoundaryWarning> $warnings */
    public function __construct(
        public PaddockBoundaryView $view,
        public array $warnings,
    ) {
    }
}
