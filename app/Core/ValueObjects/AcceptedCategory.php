<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\AnimalSex;

/**
 * A category a batch type receives; a null subcategory means the whole category and a null sex
 * means both sexes ("Ternero en Recría Macho" takes Ternero, male only).
 */
final readonly class AcceptedCategory
{
    public function __construct(
        public int $categoryId,
        public ?int $subcategoryId = null,
        public ?AnimalSex $sex = null
    ) {
    }

    /** @return array{category_id: int, subcategory_id: ?int, sex: ?string} */
    public function toArray(): array
    {
        return [
            'category_id' => $this->categoryId,
            'subcategory_id' => $this->subcategoryId,
            'sex' => $this->sex?->value,
        ];
    }
}
