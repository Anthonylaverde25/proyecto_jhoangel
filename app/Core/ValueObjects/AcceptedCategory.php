<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * A category a batch type is meant to receive; a null subcategory means the whole category.
 */
final readonly class AcceptedCategory
{
    public function __construct(
        public int $categoryId,
        public ?int $subcategoryId = null
    ) {
    }

    /** @return array{category_id: int, subcategory_id: ?int} */
    public function toArray(): array
    {
        return ['category_id' => $this->categoryId, 'subcategory_id' => $this->subcategoryId];
    }
}
