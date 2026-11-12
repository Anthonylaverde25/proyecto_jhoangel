<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Read model of the replacement heifers: one flat row per heifer of the own herd (not dead, not
 * sold, not on a third party's field) whose category is Vaquillona, for the structure and
 * uniformity analysis of the assistant and the MCP.
 *
 * A heifer is replacement because its subcategory says so (Vaquillona / Reposición): a declared
 * fact that travels with the animal. Heifers without subcategory are returned too, marked
 * UNDECLARED, so the analysis can say how many have no destination yet; heifers declared for
 * slaughter or sale are left out.
 */
interface IReplacementHeiferReader
{
    /** @return list<array<string, mixed>> */
    public function heifers(int $companyId, ?int $batchId = null): array;
}
