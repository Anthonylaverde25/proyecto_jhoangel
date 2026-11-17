<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Core\Enums\DehorningMethod;

final readonly class RegisterDehorningDTO
{
    /**
     * @param list<array{caravan_id: int}> $items
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public string $dehornedOn,
        public ?DehorningMethod $method,
        public ?string $notes,
        public array $items
    ) {
    }
}
