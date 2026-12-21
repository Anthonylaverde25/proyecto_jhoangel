<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\PaddockBoundaryEntity;
use App\Core\Enums\PaddockKind;

/** A current outline as the map shows it: the version plus what it needs of its paddock. */
final readonly class PaddockBoundaryView
{
    public function __construct(
        public PaddockBoundaryEntity $boundary,
        public string $paddockName,
        public ?string $paddockCode,
        public PaddockKind $paddockKind,
        public bool $paddockActive,
        /** Declared hectares of the paddock ("100.00"), null when it has none. */
        public ?string $declaredAreaHa,
        /** Who drew this version, null when the user no longer exists. */
        public ?string $drawnBy,
    ) {
    }
}
