<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\DecimalColumn;
use App\Core\Enums\ItemDocumentType;
use App\Core\Interfaces\IStockAccountingReader;
use App\Core\ValueObjects\StockAccountingFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic accounting reconciliation of stocked supplies for a period.
 * Every query filters explicitly by company_id (D15, layer 2).
 */
final class EloquentStockAccountingReader implements IStockAccountingReader
{
    private const SCALE = 4;

    public function summarize(StockAccountingFilters $filters, int $companyId): array
    {
        $consolidated = $filters->warehouseId === null;
        $warehouse = $filters->warehouseId === null ? null : $this->findWarehouse($filters->warehouseId, $companyId);
        $roots = $this->rootCategories($companyId);
        $movements = $this->fetchMovements($filters, $companyId);
        $nettedDocIds = $this->findNettedDocumentIds($movements, $filters->from, $filters->to);
        $lastPurchases = $this->lastPurchasesByItem($filters->to, $companyId);

        $openingValue = '0.0000';
        $entries = $this->initEntryBuckets($consolidated);
        $exits = $this->initExitBuckets($consolidated);
        $adjustments = $this->initAdjustmentBuckets();

        $itemStats = [];
        $cellBalances = [];
        $categoryConsumptions = [];
        $zeroCostExits = [];
        $transfersSeen = [];
        $reversalsSeen = [];

        foreach ($movements as $row) {
            $occurredDate = substr((string) $row->occurred_at, 0, 10);
            $qty = DecimalColumn::read($row->quantity, self::SCALE);
            $unvaluedQty = DecimalColumn::read($row->unvalued_quantity ?? '0', self::SCALE);
            $totalCost = DecimalColumn::read($row->total_cost, self::SCALE);
            $dir = (int) $row->direction;
            $signedQty = $dir === 0 ? '0.0000' : ($dir > 0 ? $qty : bcmul($qty, '-1', self::SCALE));
            $signedVal = $this->signedValue($row, $totalCost);
            $itemId = (int) $row->item_id;
            $cellKey = "{$row->warehouse_id}:{$itemId}";

            $cellBalances[$cellKey] ??= [
                'item_id' => $itemId,
                'item_name' => (string) $row->item_name,
                'unit_symbol' => $row->unit_symbol,
                'warehouse_id' => (int) $row->warehouse_id,
                'warehouse_code' => (string) $row->warehouse_code,
                'warehouse_name' => (string) $row->warehouse_name,
                'quantity' => '0.0000',
            ];
            $cellBalances[$cellKey]['quantity'] = bcadd($cellBalances[$cellKey]['quantity'], $signedQty, self::SCALE);

            $rootCat = $roots[(int) ($row->item_category_id ?? 0)] ?? ['id' => null, 'name' => 'Sin categoría'];
            $itemStats[$itemId] ??= [
                'item_id' => $itemId,
                'code' => (string) ($row->item_code ?? ''),
                'name' => (string) $row->item_name,
                'unit_symbol' => $row->unit_symbol,
                'category' => $rootCat['name'],
                'opening_quantity' => '0.0000',
                'opening_value' => '0.0000',
                'entries_quantity' => '0.0000',
                'entries_value' => '0.0000',
                'exits_quantity' => '0.0000',
                'exits_value' => '0.0000',
                'adjustments_value' => '0.0000',
                'closing_quantity' => '0.0000',
                'closing_value' => '0.0000',
                'unvalued_balance' => '0.0000',
            ];

            $unvaluedDelta = $this->signedUnvaluedDelta($row, $qty, $unvaluedQty);
            $itemStats[$itemId]['unvalued_balance'] = bcadd($itemStats[$itemId]['unvalued_balance'], $unvaluedDelta, self::SCALE);

            // Opening balance (before period start)
            if ($occurredDate < $filters->from) {
                $openingValue = bcadd($openingValue, $signedVal, self::SCALE);
                $itemStats[$itemId]['opening_quantity'] = bcadd($itemStats[$itemId]['opening_quantity'], $signedQty, self::SCALE);
                $itemStats[$itemId]['opening_value'] = bcadd($itemStats[$itemId]['opening_value'], $signedVal, self::SCALE);
                continue;
            }

            // Inside period [from, to]
            $docId = (int) $row->document_id;
            $docType = (string) $row->document_type;

            // Record same-period netted reversals in annex once and skip from gross totals
            if (isset($nettedDocIds[$docId])) {
                if ($docType === ItemDocumentType::REVERSAL->value) {
                    $reversalsSeen[$docId] ??= [
                        'document_id' => $docId,
                        'document_number' => (int) $row->document_number,
                        'occurred_at' => $occurredDate,
                        'reverses_document_id' => (int) $row->reverses_document_id,
                        'reverses_number' => (int) $row->reversed_number,
                        'reverses_type_label' => $row->reversed_type ? ItemDocumentType::from($row->reversed_type)->label() : '',
                        'warehouse_code' => (string) $row->warehouse_code,
                        'amount' => '0.0000',
                    ];
                    $reversalsSeen[$docId]['amount'] = bcadd($reversalsSeen[$docId]['amount'], $totalCost, self::SCALE);
                }
                continue;
            }

            // Record transfers in annex; skip from consolidated totals (net zero at company level)
            if ($docType === ItemDocumentType::TRANSFER_OUT->value || $docType === ItemDocumentType::TRANSFER_IN->value) {
                $key = $docType === ItemDocumentType::TRANSFER_OUT->value ? $docId : (int) ($row->paired_document_id ?? $docId);
                if (!$consolidated || $docType === ItemDocumentType::TRANSFER_OUT->value) {
                    $route = $docType === ItemDocumentType::TRANSFER_OUT->value
                        ? "{$row->warehouse_code} → {$row->paired_in_code}"
                        : "{$row->paired_out_code} → {$row->warehouse_code}";
                    $transfersSeen[$key] ??= [
                        'document_id' => $docId,
                        'document_number' => (int) $row->document_number,
                        'occurred_at' => $occurredDate,
                        'route' => $route,
                        'amount' => '0.0000',
                        'direction' => $dir,
                    ];
                    $transfersSeen[$key]['amount'] = bcadd($transfersSeen[$key]['amount'], $totalCost, self::SCALE);
                }
                if ($consolidated) {
                    continue;
                }
            }

            // Classify into reconciliation buckets + item movements
            $this->accumulatePeriodMovement(
                $row,
                $occurredDate,
                $dir,
                $qty,
                $unvaluedQty,
                $totalCost,
                $signedVal,
                $rootCat,
                $entries,
                $exits,
                $adjustments,
                $itemStats[$itemId],
                $categoryConsumptions,
                $zeroCostExits,
            );
        }

        // Compute closing totals per item and overall equation
        $totalEntries = $this->sumBucketAmounts($entries);
        $totalExits = $this->sumBucketAmounts($exits);
        $totalAdjustments = $this->sumBucketAmounts($adjustments);
        $closingValue = bcadd(bcsub(bcadd($openingValue, $totalEntries, self::SCALE), $totalExits, self::SCALE), $totalAdjustments, self::SCALE);

        $twoMonthsAgo = CarbonImmutable::parse($filters->to)->subMonths(2)->toDateString();
        $itemsOut = [];
        foreach ($itemStats as $itemId => $stat) {
            $closingQty = bcsub(bcadd($stat['opening_quantity'], $stat['entries_quantity'], self::SCALE), $stat['exits_quantity'], self::SCALE);
            $closingVal = bcadd(bcsub(bcadd($stat['opening_value'], $stat['entries_value'], self::SCALE), $stat['exits_value'], self::SCALE), $stat['adjustments_value'], self::SCALE);
            $hasActivity = bccomp($stat['opening_quantity'], '0', self::SCALE) !== 0
                || bccomp($stat['entries_quantity'], '0', self::SCALE) !== 0
                || bccomp($stat['exits_quantity'], '0', self::SCALE) !== 0
                || bccomp($stat['adjustments_value'], '0', self::SCALE) !== 0
                || bccomp($closingQty, '0', self::SCALE) !== 0;
            if (!$hasActivity) {
                continue;
            }

            $last = $lastPurchases[$itemId] ?? null;
            $itemsOut[] = [
                'item_id' => $stat['item_id'],
                'code' => $stat['code'],
                'name' => $stat['name'],
                'unit_symbol' => $stat['unit_symbol'],
                'category' => $stat['category'],
                'opening_quantity' => $stat['opening_quantity'],
                'opening_value' => $stat['opening_value'],
                'entries_quantity' => $stat['entries_quantity'],
                'entries_value' => $stat['entries_value'],
                'exits_quantity' => $stat['exits_quantity'],
                'exits_value' => $stat['exits_value'],
                'adjustments_value' => $stat['adjustments_value'],
                'closing_quantity' => $closingQty,
                'closing_value' => $closingVal,
                'unvalued_quantity' => bccomp($stat['unvalued_balance'], '0', self::SCALE) > 0 ? $stat['unvalued_balance'] : '0.0000',
                'is_negative' => bccomp($closingQty, '0', self::SCALE) < 0,
                'last_purchase_unit_cost' => $last['unit_cost'] ?? null,
                'last_purchase_date' => $last['occurred_at'] ?? null,
                'last_purchase_in_bimestre' => $last !== null && $last['occurred_at'] >= $twoMonthsAgo,
            ];
        }
        usort($itemsOut, fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']));

        $negativeBalances = array_values(array_filter(
            $cellBalances,
            fn (array $c) => bccomp($c['quantity'], '0', self::SCALE) < 0,
        ));
        $unvaluedLots = $this->pendingUnvaluedLots($filters, $companyId);
        $unabsorbed = $this->unabsorbedCostsInPeriod($filters, $companyId);

        $isToToday = $filters->to >= now()->toDateString();
        $materializedValue = $isToToday ? $this->materializedStockValue($filters->warehouseId, $companyId) : null;
        $materializedDiff = $materializedValue !== null ? bcsub($materializedValue, $closingValue, self::SCALE) : null;

        $categoryList = array_values(array_map(fn (array $c) => [
            'category_id' => $c['category_id'],
            'category_name' => $c['category_name'],
            'productive_cost' => $c['productive_cost'],
            'general_cost' => $c['general_cost'],
            'total_cost' => $c['total_cost'],
            'documents_count' => count($c['docs']),
        ], $categoryConsumptions));
        usort($categoryList, fn (array $a, array $b) => bccomp($b['total_cost'], $a['total_cost'], self::SCALE));

        return [
            'period' => [
                'from' => $filters->from,
                'to' => $filters->to,
                'scope' => $consolidated ? 'COMPANY' : 'WAREHOUSE',
                'warehouse' => $warehouse,
                'valuation_basis' => 'Valores expresados netos de IVA recuperable (Costo Promedio Ponderado por depósito).',
            ],
            'reconciliation' => [
                'opening_value' => $openingValue,
                'total_entries' => $totalEntries,
                'total_exits' => $totalExits,
                'total_adjustments' => $totalAdjustments,
                'closing_value' => $closingValue,
                'materialized_value' => $materializedValue,
                'materialized_diff' => $materializedDiff,
                'entries' => array_values(array_map([$this, 'formatBucket'], $entries)),
                'exits' => array_values(array_map([$this, 'formatBucket'], $exits)),
                'adjustments' => array_values(array_filter(
                    array_map([$this, 'formatBucket'], $adjustments),
                    fn (array $b) => $b['documents_count'] > 0 || bccomp($b['amount'], '0', self::SCALE) !== 0,
                )),
            ],
            'health' => [
                'unvalued_lots' => $unvaluedLots,
                'negative_balances' => [
                    'count' => count($negativeBalances),
                    'items' => $negativeBalances,
                ],
                'zero_cost_exits' => [
                    'count' => count($zeroCostExits),
                    'items' => $zeroCostExits,
                ],
                'unabsorbed_costs' => $unabsorbed,
            ],
            'consumptions_by_category' => $categoryList,
            'items' => $itemsOut,
            'annexes' => [
                'transfers' => array_values($transfersSeen),
                'reversals' => array_values($reversalsSeen),
            ],
        ];
    }

    /** @return Collection<int, object> */
    private function fetchMovements(StockAccountingFilters $filters, int $companyId): Collection
    {
        return DB::table('stock_movements as m')
            ->join('item_document_lines as l', 'l.id', '=', 'm.item_document_line_id')
            ->join('item_documents as d', 'd.id', '=', 'l.item_document_id')
            ->join('items as i', 'i.id', '=', 'm.item_id')
            ->join('units_of_measure as u', 'u.id', '=', 'i.unit_of_measure_id')
            ->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('item_documents as rev', 'rev.id', '=', 'd.reverses_document_id')
            ->leftJoin('item_documents as revby', 'revby.reverses_document_id', '=', 'd.id')
            ->leftJoin('item_documents as tout', 'tout.id', '=', 'd.paired_document_id')
            ->leftJoin('warehouses as wout', 'wout.id', '=', 'tout.warehouse_id')
            ->leftJoin('item_documents as tin', 'tin.paired_document_id', '=', 'd.id')
            ->leftJoin('warehouses as win', 'win.id', '=', 'tin.warehouse_id')
            ->where('m.company_id', $companyId)
            ->when($filters->warehouseId !== null, fn ($q) => $q->where('m.warehouse_id', $filters->warehouseId))
            ->where('d.occurred_at', '<=', $filters->to . ' 23:59:59')
            ->orderBy('m.id')
            ->get([
                'm.id', 'm.warehouse_id', 'm.item_id', 'm.direction', 'm.quantity', 'm.total_cost',
                'm.unvalued_quantity', 'd.id as document_id', 'd.number as document_number', 'd.type as document_type',
                'd.occurred_at', 'd.batch_id', 'd.service_order_id', 'd.reverses_document_id', 'd.paired_document_id',
                'rev.type as reversed_type', 'rev.number as reversed_number', 'rev.occurred_at as reversed_occurred_at',
                'revby.id as reversed_by_id', 'revby.occurred_at as reversed_by_occurred_at',
                'w.code as warehouse_code', 'w.name as warehouse_name',
                'wout.code as paired_out_code', 'win.code as paired_in_code',
                'i.code as item_code', 'i.name as item_name', 'i.item_category_id', 'u.symbol as unit_symbol',
            ]);
    }

    /**
     * Identifies document pairs (original + reversal) that both occurred inside [from, to]
     * and cancel each other out cleanly (net zero quantity and value).
     *
     * @param Collection<int, object> $movements
     * @return array<int, true>
     */
    private function findNettedDocumentIds(Collection $movements, string $from, string $to): array
    {
        $byDoc = [];
        foreach ($movements as $row) {
            $date = substr((string) $row->occurred_at, 0, 10);
            if ($date < $from || $date > $to) {
                continue;
            }
            $docId = (int) $row->document_id;
            $qty = DecimalColumn::read($row->quantity, self::SCALE);
            $dir = (int) $row->direction;
            $signedQty = $dir === 0 ? '0.0000' : ($dir > 0 ? $qty : bcmul($qty, '-1', self::SCALE));
            $signedVal = $this->signedValue($row, DecimalColumn::read($row->total_cost, self::SCALE));

            $byDoc[$docId] ??= [
                'type' => (string) $row->document_type,
                'reverses_id' => $row->reverses_document_id === null ? null : (int) $row->reverses_document_id,
                'qty' => '0.0000',
                'val' => '0.0000',
            ];
            $byDoc[$docId]['qty'] = bcadd($byDoc[$docId]['qty'], $signedQty, self::SCALE);
            $byDoc[$docId]['val'] = bcadd($byDoc[$docId]['val'], $signedVal, self::SCALE);
        }

        $netted = [];
        foreach ($byDoc as $docId => $info) {
            if ($info['type'] !== ItemDocumentType::REVERSAL->value || $info['reverses_id'] === null) {
                continue;
            }
            $origId = $info['reverses_id'];
            if (!isset($byDoc[$origId])) {
                continue;
            }
            $netQty = bcadd($byDoc[$origId]['qty'], $info['qty'], self::SCALE);
            $netVal = bcadd($byDoc[$origId]['val'], $info['val'], self::SCALE);
            if (bccomp($netQty, '0', self::SCALE) === 0 && bccomp($netVal, '0', self::SCALE) === 0) {
                $netted[$origId] = true;
                $netted[$docId] = true;
            }
        }

        return $netted;
    }

    private function signedValue(object $row, string $totalCost): string
    {
        $dir = (int) $row->direction;
        if ($dir > 0) {
            return $totalCost;
        }
        if ($dir < 0) {
            return bcmul($totalCost, '-1', self::SCALE);
        }

        $type = (string) $row->document_type;
        $reversedType = (string) ($row->reversed_type ?? '');
        $reducesValue = $type === ItemDocumentType::PRICE_CREDIT->value
            || ($type === ItemDocumentType::REVERSAL->value && $reversedType === ItemDocumentType::VALUATION->value);

        return $reducesValue ? bcmul($totalCost, '-1', self::SCALE) : $totalCost;
    }

    private function signedUnvaluedDelta(object $row, string $qty, string $unvaluedQty): string
    {
        $dir = (int) $row->direction;
        if ($dir > 0) {
            return $unvaluedQty;
        }
        if ($dir < 0) {
            return bcmul($unvaluedQty, '-1', self::SCALE);
        }

        $type = (string) $row->document_type;
        if ($type === ItemDocumentType::VALUATION->value) {
            return bcmul($qty, '-1', self::SCALE);
        }
        if ($type === ItemDocumentType::REVERSAL->value && (string) ($row->reversed_type ?? '') === ItemDocumentType::VALUATION->value) {
            return $qty;
        }

        return '0.0000';
    }

    /**
     * @param array{id: ?int, name: string} $rootCat
     * @param array<string, array<string, mixed>> $entries
     * @param array<string, array<string, mixed>> $exits
     * @param array<string, array<string, mixed>> $adjustments
     * @param array<string, mixed> $itemStat
     * @param array<string, array<string, mixed>> $categoryConsumptions
     * @param list<array<string, mixed>> $zeroCostExits
     */
    private function accumulatePeriodMovement(
        object $row,
        string $occurredDate,
        int $dir,
        string $qty,
        string $unvaluedQty,
        string $totalCost,
        string $signedVal,
        array $rootCat,
        array &$entries,
        array &$exits,
        array &$adjustments,
        array &$itemStat,
        array &$categoryConsumptions,
        array &$zeroCostExits,
    ): void {
        $docId = (int) $row->document_id;
        $docType = (string) $row->document_type;

        // Reversal of a prior-period document (or non-zero netted pair) -> explicit adjustment line
        if ($docType === ItemDocumentType::REVERSAL->value) {
            $adjustments['PRIOR_REVERSAL']['amount'] = bcadd($adjustments['PRIOR_REVERSAL']['amount'], $signedVal, self::SCALE);
            $adjustments['PRIOR_REVERSAL']['docs'][$docId] = true;
            if ($dir > 0) {
                $itemStat['entries_quantity'] = bcadd($itemStat['entries_quantity'], $qty, self::SCALE);
            } elseif ($dir < 0) {
                $itemStat['exits_quantity'] = bcadd($itemStat['exits_quantity'], $qty, self::SCALE);
            }
            $itemStat['adjustments_value'] = bcadd($itemStat['adjustments_value'], $signedVal, self::SCALE);
            return;
        }

        if ($dir > 0) {
            $itemStat['entries_quantity'] = bcadd($itemStat['entries_quantity'], $qty, self::SCALE);
            $itemStat['entries_value'] = bcadd($itemStat['entries_value'], $totalCost, self::SCALE);
            $key = match ($docType) {
                ItemDocumentType::PURCHASE->value => 'PURCHASE',
                ItemDocumentType::DELIVERY_RECEIPT->value => 'DELIVERY_RECEIPT',
                ItemDocumentType::INITIAL->value => 'INITIAL',
                ItemDocumentType::SEMEN_RECEIPT->value => 'SEMEN_RECEIPT',
                ItemDocumentType::COUNT_ADJUSTMENT->value => 'COUNT_SURPLUS',
                ItemDocumentType::TRANSFER_IN->value => 'TRANSFER_IN',
                default => 'INITIAL',
            };
            if (isset($entries[$key])) {
                $entries[$key]['amount'] = bcadd($entries[$key]['amount'], $totalCost, self::SCALE);
                $entries[$key]['docs'][$docId] = true;
                if (bccomp($unvaluedQty, '0', self::SCALE) > 0) {
                    $entries[$key]['has_unvalued'] = true;
                }
            }
            return;
        }

        if ($dir < 0) {
            $itemStat['exits_quantity'] = bcadd($itemStat['exits_quantity'], $qty, self::SCALE);
            $itemStat['exits_value'] = bcadd($itemStat['exits_value'], $totalCost, self::SCALE);

            $isProductive = $row->batch_id !== null || $row->service_order_id !== null;
            $key = match ($docType) {
                ItemDocumentType::CONSUMPTION->value => $isProductive ? 'CONSUMPTION_PRODUCTIVE' : 'CONSUMPTION_GENERAL',
                ItemDocumentType::RETURN_TO_PROVIDER->value => 'RETURN_TO_PROVIDER',
                ItemDocumentType::COUNT_ADJUSTMENT->value => 'COUNT_SHORTAGE',
                ItemDocumentType::TRANSFER_OUT->value => 'TRANSFER_OUT',
                default => 'CONSUMPTION_GENERAL',
            };
            if (isset($exits[$key])) {
                $exits[$key]['amount'] = bcadd($exits[$key]['amount'], $totalCost, self::SCALE);
                $exits[$key]['docs'][$docId] = true;
            }

            if ($docType === ItemDocumentType::CONSUMPTION->value) {
                $catKey = (string) ($rootCat['id'] ?? 'none');
                $categoryConsumptions[$catKey] ??= [
                    'category_id' => $rootCat['id'],
                    'category_name' => $rootCat['name'],
                    'productive_cost' => '0.0000',
                    'general_cost' => '0.0000',
                    'total_cost' => '0.0000',
                    'docs' => [],
                ];
                if ($isProductive) {
                    $categoryConsumptions[$catKey]['productive_cost'] = bcadd($categoryConsumptions[$catKey]['productive_cost'], $totalCost, self::SCALE);
                } else {
                    $categoryConsumptions[$catKey]['general_cost'] = bcadd($categoryConsumptions[$catKey]['general_cost'], $totalCost, self::SCALE);
                }
                $categoryConsumptions[$catKey]['total_cost'] = bcadd($categoryConsumptions[$catKey]['total_cost'], $totalCost, self::SCALE);
                $categoryConsumptions[$catKey]['docs'][$docId] = true;
            }

            if (
                in_array($docType, [ItemDocumentType::CONSUMPTION->value, ItemDocumentType::COUNT_ADJUSTMENT->value], true)
                && bccomp($totalCost, '0', self::SCALE) === 0
            ) {
                $zeroCostExits[] = [
                    'document_id' => $docId,
                    'document_number' => (int) $row->document_number,
                    'document_type_label' => ItemDocumentType::from($docType)->label(),
                    'occurred_at' => $occurredDate,
                    'item_name' => (string) $row->item_name,
                    'quantity' => $qty,
                    'unit_symbol' => $row->unit_symbol,
                    'warehouse_code' => (string) $row->warehouse_code,
                ];
            }
            return;
        }

        // direction === 0 (VALUATION or PRICE_CREDIT)
        $itemStat['adjustments_value'] = bcadd($itemStat['adjustments_value'], $signedVal, self::SCALE);
        $key = $docType === ItemDocumentType::PRICE_CREDIT->value ? 'PRICE_CREDIT' : 'VALUATION';
        $adjustments[$key]['amount'] = bcadd($adjustments[$key]['amount'], $signedVal, self::SCALE);
        $adjustments[$key]['docs'][$docId] = true;
    }

    /** @return array<string, array<string, mixed>> */
    private function initEntryBuckets(bool $consolidated): array
    {
        $buckets = [
            'PURCHASE' => $this->bucket('PURCHASE', 'Compras facturadas', 'Activo Insumos ↔ Proveedores', 'Comprobante fiscal'),
            'DELIVERY_RECEIPT' => $this->bucket('DELIVERY_RECEIPT', 'Remitos recibidos', 'Activo Insumos ↔ Compras a facturar', 'Remito'),
            'INITIAL' => $this->bucket('INITIAL', 'Stock inicial', 'Activo Insumos ↔ Patrimonio / Apertura', 'Operación interna'),
            'SEMEN_RECEIPT' => $this->bucket('SEMEN_RECEIPT', 'Ingresos de semen sin factura', 'Definir contrapartida contable', 'Sin factura', true),
            'COUNT_SURPLUS' => $this->bucket('COUNT_SURPLUS', 'Sobrantes por conteo físico', 'Resultado + · Diferencia de inventario', 'Operación interna'),
        ];
        if (!$consolidated) {
            $buckets['TRANSFER_IN'] = $this->bucket('TRANSFER_IN', 'Transferencias recibidas', 'Movimiento interno entre depósitos', 'Operación interna');
        }

        return $buckets;
    }

    /** @return array<string, array<string, mixed>> */
    private function initExitBuckets(bool $consolidated): array
    {
        $buckets = [
            'CONSUMPTION_PRODUCTIVE' => $this->bucket('CONSUMPTION_PRODUCTIVE', 'Consumos productivos (lotes / inseminación)', 'Costo directo ganadero', 'Operación interna'),
            'CONSUMPTION_GENERAL' => $this->bucket('CONSUMPTION_GENERAL', 'Consumos de uso general', 'Gasto operativo / estructura', 'Operación interna'),
            'RETURN_TO_PROVIDER' => $this->bucket('RETURN_TO_PROVIDER', 'Devoluciones a proveedores', 'Reduce Activo ↔ Proveedores (NC)', 'Comprobante fiscal'),
            'COUNT_SHORTAGE' => $this->bucket('COUNT_SHORTAGE', 'Faltantes por conteo físico', 'Pérdida / merma · Dif. de inventario', 'Operación interna'),
        ];
        if (!$consolidated) {
            $buckets['TRANSFER_OUT'] = $this->bucket('TRANSFER_OUT', 'Transferencias enviadas', 'Movimiento interno entre depósitos', 'Operación interna');
        }

        return $buckets;
    }

    /** @return array<string, array<string, mixed>> */
    private function initAdjustmentBuckets(): array
    {
        return [
            'VALUATION' => $this->bucket('VALUATION', 'Valorizaciones de remitos e impuestos no recuperables', 'Ajuste de valuación de existencias', 'Comprobante fiscal'),
            'PRICE_CREDIT' => $this->bucket('PRICE_CREDIT', 'Bonificaciones de proveedor (absorbidas por stock)', 'Menor costo de existencias (NC precio)', 'Comprobante fiscal'),
            'PRIOR_REVERSAL' => $this->bucket('PRIOR_REVERSAL', 'Anulaciones de períodos anteriores', 'Contra-asiento de operación previa', 'Operación interna'),
        ];
    }

    /** @return array<string, mixed> */
    private function bucket(string $key, string $label, string $account, string $support, bool $attention = false): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'account' => $account,
            'documentary_support' => $support,
            'attention' => $attention,
            'has_unvalued' => false,
            'amount' => '0.0000',
            'docs' => [],
        ];
    }

    /** @param array<string, mixed> $bucket @return array<string, mixed> */
    private function formatBucket(array $bucket): array
    {
        return [
            'key' => $bucket['key'],
            'label' => $bucket['label'],
            'account' => $bucket['account'],
            'documentary_support' => $bucket['documentary_support'],
            'attention' => $bucket['attention'] && count($bucket['docs']) > 0,
            'has_unvalued' => $bucket['has_unvalued'],
            'documents_count' => count($bucket['docs']),
            'amount' => $bucket['amount'],
        ];
    }

    /** @param array<string, array<string, mixed>> $buckets */
    private function sumBucketAmounts(array $buckets): string
    {
        $sum = '0.0000';
        foreach ($buckets as $b) {
            $sum = bcadd($sum, $b['amount'], self::SCALE);
        }

        return $sum;
    }

    /**
     * Latest valued purchase (PURCHASE or VALUATION) per item up to $to:
     * provides the Income Tax Art. 56 (last 2 months) and RT 54 replacement reference.
     *
     * @return array<int, array{unit_cost: string, occurred_at: string}>
     */
    private function lastPurchasesByItem(string $to, int $companyId): array
    {
        $rows = DB::table('item_document_lines as l')
            ->join('item_documents as d', 'd.id', '=', 'l.item_document_id')
            ->where('d.company_id', $companyId)
            ->whereIn('d.type', [ItemDocumentType::PURCHASE->value, ItemDocumentType::VALUATION->value])
            ->whereNotNull('l.unit_cost')
            ->where('l.quantity', '>', 0)
            ->where('d.occurred_at', '<=', $to . ' 23:59:59')
            ->whereNotExists(fn ($q) => $q->from('item_documents as r')->whereColumn('r.reverses_document_id', 'd.id'))
            ->orderByDesc('d.occurred_at')
            ->orderByDesc('l.id')
            ->get(['l.item_id', 'l.unit_cost', 'd.occurred_at']);

        $result = [];
        foreach ($rows as $row) {
            $itemId = (int) $row->item_id;
            if (!isset($result[$itemId])) {
                $result[$itemId] = [
                    'unit_cost' => DecimalColumn::read($row->unit_cost, 6),
                    'occurred_at' => substr((string) $row->occurred_at, 0, 10),
                ];
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function pendingUnvaluedLots(StockAccountingFilters $filters, int $companyId): array
    {
        $rows = DB::table('stock_unvalued_lots as lot')
            ->join('item_document_lines as rl', 'rl.id', '=', 'lot.receipt_line_id')
            ->join('item_documents as d', 'd.id', '=', 'rl.item_document_id')
            ->join('items as i', 'i.id', '=', 'lot.item_id')
            ->join('units_of_measure as u', 'u.id', '=', 'i.unit_of_measure_id')
            ->join('warehouses as w', 'w.id', '=', 'lot.warehouse_id')
            ->where('lot.company_id', $companyId)
            ->where('lot.status', 'PENDING')
            ->when($filters->warehouseId !== null, fn ($q) => $q->where('lot.warehouse_id', $filters->warehouseId))
            ->where('d.occurred_at', '<=', $filters->to . ' 23:59:59')
            ->orderBy('d.occurred_at')
            ->get([
                'lot.quantity', 'lot.remaining_quantity', 'd.id as document_id', 'd.number as document_number',
                'd.occurred_at', 'i.id as item_id', 'i.name as item_name', 'u.symbol as unit_symbol', 'w.code as warehouse_code',
            ]);

        $items = [];
        $docs = [];
        foreach ($rows as $r) {
            $qty = DecimalColumn::read($r->quantity, self::SCALE);
            $rem = DecimalColumn::read($r->remaining_quantity, self::SCALE);
            $docs[(int) $r->document_id] = true;
            $items[] = [
                'document_id' => (int) $r->document_id,
                'document_number' => (int) $r->document_number,
                'occurred_at' => substr((string) $r->occurred_at, 0, 10),
                'item_id' => (int) $r->item_id,
                'item_name' => (string) $r->item_name,
                'unit_symbol' => $r->unit_symbol,
                'warehouse_code' => (string) $r->warehouse_code,
                'remaining_quantity' => $rem,
                'consumed_quantity' => bcsub($qty, $rem, self::SCALE),
            ];
        }

        return [
            'documents_count' => count($docs),
            'lots_count' => count($items),
            'items' => $items,
        ];
    }

    /** @return array<string, mixed> */
    private function unabsorbedCostsInPeriod(StockAccountingFilters $filters, int $companyId): array
    {
        $rows = DB::table('item_document_lines as l')
            ->join('item_documents as d', 'd.id', '=', 'l.item_document_id')
            ->join('items as i', 'i.id', '=', 'l.item_id')
            ->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')
            ->where('d.company_id', $companyId)
            ->when($filters->warehouseId !== null, fn ($q) => $q->where('d.warehouse_id', $filters->warehouseId))
            ->where('d.occurred_at', '>=', $filters->from . ' 00:00:00')
            ->where('d.occurred_at', '<=', $filters->to . ' 23:59:59')
            ->whereNotNull('l.unabsorbed_cost')
            ->where('l.unabsorbed_cost', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('item_documents as r')->whereColumn('r.reverses_document_id', 'd.id'))
            ->get(['d.id as document_id', 'd.number as document_number', 'd.type', 'd.occurred_at', 'l.unabsorbed_cost', 'i.name as item_name', 'w.code as warehouse_code']);

        $priceCredit = '0.0000';
        $valuation = '0.0000';
        $items = [];
        foreach ($rows as $r) {
            $amt = DecimalColumn::read($r->unabsorbed_cost, self::SCALE);
            if ($r->type === ItemDocumentType::PRICE_CREDIT->value) {
                $priceCredit = bcadd($priceCredit, $amt, self::SCALE);
            } else {
                $valuation = bcadd($valuation, $amt, self::SCALE);
            }
            $items[] = [
                'document_id' => (int) $r->document_id,
                'document_number' => (int) $r->document_number,
                'type' => (string) $r->type,
                'occurred_at' => substr((string) $r->occurred_at, 0, 10),
                'item_name' => (string) $r->item_name,
                'warehouse_code' => (string) $r->warehouse_code,
                'amount' => $amt,
            ];
        }

        return [
            'lines_count' => count($items),
            'price_credit_amount' => $priceCredit,
            'valuation_amount' => $valuation,
            'net_amount' => bcsub($valuation, $priceCredit, self::SCALE),
            'items' => $items,
        ];
    }

    private function materializedStockValue(?int $warehouseId, int $companyId): string
    {
        $rows = DB::table('item_stocks')
            ->where('company_id', $companyId)
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->get(['quantity', 'unvalued_quantity', 'average_unit_cost']);

        $sum = '0.0000';
        foreach ($rows as $r) {
            $valued = bcsub(DecimalColumn::read($r->quantity, self::SCALE), DecimalColumn::read($r->unvalued_quantity ?? '0', self::SCALE), self::SCALE);
            if (bccomp($valued, '0', self::SCALE) > 0) {
                $sum = bcadd($sum, bcmul($valued, DecimalColumn::read($r->average_unit_cost, 6), self::SCALE), self::SCALE);
            }
        }

        return $sum;
    }

    /** @return array{id: int, code: string, name: string}|null */
    private function findWarehouse(int $warehouseId, int $companyId): ?array
    {
        $row = DB::table('warehouses')
            ->where('company_id', $companyId)
            ->where('id', $warehouseId)
            ->first(['id', 'code', 'name']);

        return $row === null ? null : ['id' => (int) $row->id, 'code' => (string) $row->code, 'name' => (string) $row->name];
    }

    /** @return array<int, array{id: int, name: string}> */
    private function rootCategories(int $companyId): array
    {
        $categories = DB::table('item_categories')->where('company_id', $companyId)->get(['id', 'parent_id', 'name'])->keyBy('id');
        $roots = [];
        foreach ($categories as $id => $category) {
            $current = $category;
            while ($current->parent_id !== null && isset($categories[$current->parent_id])) {
                $current = $categories[$current->parent_id];
            }
            $roots[(int) $id] = ['id' => (int) $current->id, 'name' => (string) $current->name];
        }

        return $roots;
    }
}
