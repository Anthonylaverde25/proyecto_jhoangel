<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * Period and warehouse scope for the stock accounting reconciliation summary.
 */
final readonly class StockAccountingFilters
{
    public function __construct(
        public string $from,
        public string $to,
        public ?int $warehouseId = null,
    ) {
    }

    /** @param array<string, mixed> $query */
    public static function fromArray(array $query): self
    {
        $today = now()->toDateString();
        $firstOfMonth = now()->startOfMonth()->toDateString();
        $date = fn (mixed $v): ?string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
        $id = fn (mixed $v): ?int => is_numeric($v) && (int) $v > 0 ? (int) $v : null;

        $from = $date($query['from'] ?? null) ?? $firstOfMonth;
        $to = $date($query['to'] ?? null) ?? $today;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return new self($from, $to, $id($query['warehouse_id'] ?? null));
    }
}
