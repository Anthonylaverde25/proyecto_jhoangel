<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;

/**
 * One manual category change applied to one or more caravans: same target, cause, date and note.
 * With a target batch the animals also move there in the same step (a novillito that becomes
 * novillo goes to "Novillos de Recría"); without it they stay, maybe out of their batch type.
 */
final readonly class ChangeCaravanCategoryDTO
{
    /**
     * @param list<int> $caravanIds
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public array $caravanIds,
        public int $categoryId,
        public ?int $subcategoryId,
        public CategoryChangeCause $cause,
        public string $occurredOn,
        public ?string $notes,
        public CategoryChangeSource $source,
        public ?int $targetBatchId = null
    ) {
    }
}
