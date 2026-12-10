<?php

declare(strict_types=1);

namespace App\Application\UseCases\Stock;

use App\Core\Interfaces\IStockAccountingReader;
use App\Core\ValueObjects\StockAccountingFilters;

/**
 * Builds the stock accounting reconciliation summary for a period (consolidated or per warehouse).
 */
final class GetStockAccountingSummaryUseCase
{
    public function __construct(
        private readonly IStockAccountingReader $reader,
    ) {
    }

    /** @return array<string, mixed> */
    public function __invoke(StockAccountingFilters $filters, int $companyId): array
    {
        return $this->reader->summarize($filters, $companyId);
    }
}
