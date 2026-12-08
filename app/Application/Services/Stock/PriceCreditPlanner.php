<?php

declare(strict_types=1);

namespace App\Application\Services\Stock;

use App\Core\Entities\FiscalDocumentLineEntity;
use App\Core\Interfaces\IItemDocumentRepository;
use App\Core\Interfaces\IItemStockRepository;
use App\Core\Interfaces\IWarehouseRepository;
use App\Core\Services\PurchaseRemainingShare;
use App\Core\ValueObjects\Decimal;

/**
 * Where each PRICE line of a credit note lowers the cost and which part of it the stock still takes
 * (delivery J, H2 v2). The warehouse is the one the item entered through the credited invoices (the
 * default one when none says); the share is the part of those purchases still there, under the
 * weighted average. The rest belongs to what already left and is only reported.
 */
final class PriceCreditPlanner
{
    public function __construct(
        private readonly IItemDocumentRepository $operations,
        private readonly IItemStockRepository $stocks,
        private readonly IWarehouseRepository $warehouses,
        private readonly PurchaseRemainingShare $remaining,
    ) {
    }

    /**
     * @param list<int> $invoiceIds
     * @param list<FiscalDocumentLineEntity> $lines
     * @return array<int, array{lines: list<FiscalDocumentLineEntity>, shares: array<int, Decimal>}> by warehouse id;
     *         a line without a share (no credited entry found) lets the stock take it whole
     */
    public function plan(array $invoiceIds, array $lines, int $companyId): array
    {
        $entries = $this->entries($invoiceIds, $companyId);
        $plan = [];
        foreach ($lines as $line) {
            $ofItem = $entries[$line->itemId] ?? [];
            $warehouseId = $ofItem[0]['warehouse_id'] ?? $this->warehouses->ensureDefault($companyId)->id;
            $plan[$warehouseId]['lines'][] = $line;
            $plan[$warehouseId]['shares'] ??= [];

            $weighted = [];
            foreach ($ofItem as $entry) {
                if ($entry['warehouse_id'] !== $warehouseId) {
                    continue;
                }
                $exits = array_map(
                    fn (array $exit) => ['quantity' => Decimal::of($exit['quantity']), 'balance_after' => Decimal::of($exit['balance_after'])],
                    $this->stocks->exitsAfter($warehouseId, $line->itemId, $entry['movement_id'], $companyId),
                );
                $weighted[] = ['quantity' => $entry['quantity'], 'share' => $this->remaining->ofEntry($exits)];
            }
            $share = $this->remaining->ofEntries($weighted);
            if ($share !== null && $line->id !== null) {
                $plan[$warehouseId]['shares'][$line->id] = $share;
            }
        }
        ksort($plan);

        return $plan;
    }

    /**
     * What each credited invoice brought in, by item: its receipt or valuation movement, in the order
     * they were registered.
     *
     * @param list<int> $invoiceIds
     * @return array<int, list<array{warehouse_id: int, quantity: Decimal, movement_id: int}>>
     */
    private function entries(array $invoiceIds, int $companyId): array
    {
        $entries = [];
        foreach ($invoiceIds as $invoiceId) {
            foreach ($this->operations->findAllByFiscalDocument($invoiceId, $companyId) as $operation) {
                foreach ($operation->getLines() as $line) {
                    $movementId = $line->getMovement()?->id;
                    if ($movementId === null) {
                        continue;
                    }
                    $entries[$line->getItemId()][] = [
                        'warehouse_id' => (int) $operation->getWarehouseId(),
                        'quantity' => Decimal::of($line->getQuantity()),
                        'movement_id' => $movementId,
                    ];
                }
            }
        }

        return $entries;
    }
}
