<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use Illuminate\Support\Str;

/**
 * Accounting reconciliation summary of stocked items (Bloque B).
 */
class StockAccountingSummaryTest extends StockTestCase
{
    public function test_consolidated_reconciliation_closes_equation_excludes_transfers_and_nets_same_period_reversals(): void
    {
        $baseline = $this->apiAs('GET', '/item-documents/accounting-summary?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->json();

        [$item] = $this->stockedItem('Ivermectina contable');
        $batch = $this->ownBatch();
        $mainId = (int) $this->apiAs('GET', '/warehouses')->assertOk()->json('0.id');
        $otherId = (int) $this->apiAs('POST', '/warehouses', [
            'code' => 'ALM-C' . random_int(10, 99),
            'name' => 'Galpón secundario',
        ])->assertStatus(201)->json('id');

        // Opening movement before period (2026-10-15): 100 ml @ $10 = $1.000
        $this->invoice([$this->line($item, '100', '10')], ['issued_at' => '2026-10-15'])->assertStatus(201);

        // Inside period (2026-11-01..2026-11-30):
        // 1) Purchase: 100 ml @ $20 = $2.000 (new avg = $15)
        $this->invoice([$this->line($item, '100', '20')], ['issued_at' => '2026-11-05'])->assertStatus(201);
        // 2) Productive consumption (batch): 40 ml @ $15 = $600
        $this->consume([$this->stockLine($item, '40')], [
            'occurred_at' => '2026-11-10',
            'batch_id' => $batch->id,
            'heads_treated' => 20,
        ])->assertStatus(201);
        // 3) General consumption: 10 ml @ $15 = $150
        $this->consume([$this->stockLine($item, '10')], [
            'occurred_at' => '2026-11-12',
        ])->assertStatus(201);
        // 4) Consumption reversed in the SAME period -> must be netted out of gross exits
        $voidedId = (int) $this->consume([$this->stockLine($item, '20')], [
            'occurred_at' => '2026-11-15',
        ])->assertStatus(201)->json('id');
        $this->apiAs('POST', "/item-documents/{$voidedId}/reversal", ['reason' => 'Error de carga'])->assertStatus(201);
        \App\Models\ItemDocument::withoutGlobalScopes()
            ->where('reverses_document_id', $voidedId)
            ->update(['occurred_at' => '2026-11-16 10:00:00']);

        // 5) Internal transfer ALM-01 -> ALM-Cxx: 30 ml @ $15 = $450
        $this->apiAs('POST', '/item-documents/transfers', [
            'from_warehouse_id' => $mainId,
            'to_warehouse_id' => $otherId,
            'occurred_at' => '2026-11-20',
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [$this->stockLine($item, '30')],
        ])->assertStatus(201);

        // Consolidated summary for November 2026
        $res = $this->apiAs('GET', '/item-documents/accounting-summary?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->json();

        $this->assertSame('COMPANY', $res['period']['scope']);
        $this->assertStringContainsString('IVA recuperable', $res['period']['valuation_basis']);

        // Exact closing equation across all company data
        $r = $res['reconciliation'];
        $expectedClosing = bcadd(bcsub(bcadd($r['opening_value'], $r['total_entries'], 4), $r['total_exits'], 4), $r['total_adjustments'], 4);
        $this->assertSame($expectedClosing, $r['closing_value']);

        // Exact deltas against baseline: Opening +1000, Entries +2000 (transfer excluded), Exits +750 (reversal netted), Closing +2250
        $b = $baseline['reconciliation'];
        $this->assertSame('1000.0000', bcsub($r['opening_value'], $b['opening_value'], 4));
        $this->assertSame('2000.0000', bcsub($r['total_entries'], $b['total_entries'], 4));
        $this->assertSame('750.0000', bcsub($r['total_exits'], $b['total_exits'], 4));
        $this->assertSame('0.0000', bcsub($r['total_adjustments'], $b['total_adjustments'], 4));
        $this->assertSame('2250.0000', bcsub($r['closing_value'], $b['closing_value'], 4));

        // Transfers & reversals appear in annexes
        $this->assertSame(count($baseline['annexes']['transfers']) + 1, count($res['annexes']['transfers']));
        $this->assertSame(count($baseline['annexes']['reversals']) + 1, count($res['annexes']['reversals']));

        // Item breakdown includes Income Tax Art. 56 last purchase cost & bimestre flag
        $itemRow = collect($res['items'])->firstWhere('item_id', $item);
        $this->assertSame('100.0000', $itemRow['opening_quantity']);
        $this->assertSame('150.0000', $itemRow['closing_quantity']);
        $this->assertSame('2250.0000', $itemRow['closing_value']);
        $this->assertSame('20.000000', $itemRow['last_purchase_unit_cost']);
        $this->assertSame('2026-11-05', $itemRow['last_purchase_date']);
        $this->assertTrue($itemRow['last_purchase_in_bimestre']);

        // Single warehouse view includes the transfer in its own reconciliation
        $otherRes = $this->apiAs('GET', "/item-documents/accounting-summary?from=2026-11-01&to=2026-11-30&warehouse_id={$otherId}")
            ->assertOk()
            ->json();

        $this->assertSame('WAREHOUSE', $otherRes['period']['scope']);
        $this->assertSame('0.0000', $otherRes['reconciliation']['opening_value']);
        $this->assertSame('450.0000', $otherRes['reconciliation']['total_entries']);
        $this->assertSame('450.0000', $otherRes['reconciliation']['closing_value']);
    }

    public function test_health_flags_negative_balances_zero_cost_exits_and_pending_delivery_notes(): void
    {
        [$itemA] = $this->stockedItem('Vacuna sin costo');
        [$itemB] = $this->stockedItem('Remito pendiente');

        // Zero-cost consumption leaving negative stock (-10 ml)
        $this->consume([$this->stockLine($itemA, '10')], ['occurred_at' => '2026-11-10'])->assertStatus(201);

        // Unvalued delivery note (50 ml) waiting for invoice
        $this->apiAs('POST', '/fiscal-documents', [
            'provider_id' => $this->seller->id,
            'fiscal_document_type_id' => $this->typeId('DELIVERY_NOTE'),
            'point_of_sale' => 1,
            'number' => random_int(1, 99999999),
            'issued_at' => '2026-11-12',
            'is_valued' => false,
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [[
                'item_id' => $itemB,
                'input_quantity' => '50',
                'input_unit_id' => $this->unitId('ML'),
            ]],
        ])->assertStatus(201);

        $res = $this->apiAs('GET', '/item-documents/accounting-summary?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->json();

        $neg = collect($res['health']['negative_balances']['items'])->firstWhere('item_id', $itemA);
        $this->assertNotNull($neg);
        $this->assertSame('-10.0000', $neg['quantity']);

        $zero = collect($res['health']['zero_cost_exits']['items'])->firstWhere('item_name', 'Vacuna sin costo');
        $this->assertNotNull($zero);

        $lot = collect($res['health']['unvalued_lots']['items'])->firstWhere('item_id', $itemB);
        $this->assertNotNull($lot);
        $this->assertSame('50.0000', $lot['remaining_quantity']);
    }
}
