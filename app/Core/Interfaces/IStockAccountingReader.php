<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\StockAccountingFilters;

/**
 * Read-only accounting reconciliation of stocked supplies for a period and optional warehouse.
 */
interface IStockAccountingReader
{
    /** @return array<string, mixed> */
    public function summarize(StockAccountingFilters $filters, int $companyId): array;
}
