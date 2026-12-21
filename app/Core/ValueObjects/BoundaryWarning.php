<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\PaddockBoundaryWarning;

/** One warning about a saved outline, with the figures that explain it. */
final readonly class BoundaryWarning
{
    public function __construct(
        public PaddockBoundaryWarning $code,
        public string $message,
    ) {
    }
}
