<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\DehorningMethod;

/**
 * An active dehorning of an animal: the day, method, notes, and category snapshot when performed.
 */
final readonly class DehorningRecord
{
    public function __construct(
        public int $id,
        public string $dehornedOn,
        public ?DehorningMethod $method = null,
        public ?string $notes = null,
        public ?int $categoryId = null,
        public ?string $categoryCode = null,
        public ?string $categoryName = null
    ) {
    }
}
