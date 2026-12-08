<?php

declare(strict_types=1);

namespace App\Application\UseCases\Replacement;

use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Interfaces\IReplacementHeiferReader;
use App\Core\Services\BatchCategoryFit;

/**
 * The replacement heifers of the herd, one row each: the base the assistant and the MCP use to
 * describe how the replacement is made up (generation, origin, sire, batch) and how even it is.
 *
 * Each row says whether its batch receives a heifer of its category by the catalog
 * (`batch_type_categories`), the same rule the transfer and the weaning apply: a replacement
 * heifer in a fattening batch is out of place, one in a breeding batch on service is not.
 */
final class ListReplacementHeifersUseCase
{
    public function __construct(
        private readonly IReplacementHeiferReader $reader,
        private readonly IBatchTypeRepository $batchTypes,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function __invoke(int $companyId, ?int $batchId = null): array
    {
        $rows = $this->reader->heifers($companyId, $batchId);
        if ($rows === []) {
            return [];
        }

        $fit = new BatchCategoryFit($this->batchTypes->findAllActiveWithAcceptedCategories());

        return array_map(function (array $row) use ($fit): array {
            $categoryId = $row['category_id'];
            $subcategoryId = $row['subcategory_id'];
            unset($row['category_id'], $row['subcategory_id']);

            $row['batch_fits_category'] = $row['batch'] !== null
                ? $fit->accepts($row['batch_type']['id'] ?? null, $categoryId, $subcategoryId)
                : null;

            return $row;
        }, $rows);
    }
}
