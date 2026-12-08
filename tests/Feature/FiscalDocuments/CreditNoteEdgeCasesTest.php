<?php

declare(strict_types=1);

namespace Tests\Feature\FiscalDocuments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Warehouses\WarehouseTestCase;

/**
 * Delivery J (H2), beyond the happy path: which warehouse a price-only credit lowers, what happens when
 * the goods are gone, replays, voiding after the stock moved, letter B, and which documents a credit
 * note may credit. After every load the ledger must still reconcile with the balances.
 *
 * Ivermectin is counted in ml, bought in 500 ml bottles: 10 bottles at $ 12.000 is 5.000 ml at $ 24.
 */
class CreditNoteEdgeCasesTest extends WarehouseTestCase
{
    public function test_the_price_goes_to_the_warehouse_where_the_invoice_entered(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $main = $this->defaultWarehouseId();
        $shed = $this->newWarehouse('ALM-' . random_int(100, 999), 'Galpón J');
        $this->makeDefault($shed, $main);
        $invoice = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');
        $this->makeDefault($main, $shed);

        $note = $this->creditNote([$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.warehouse_id', $shed)->json('id');

        $this->assertSame([$shed], $this->documentsOf($note, 'PRICE_CREDIT')->pluck('warehouse_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('21.600000', $this->stockIn($shed, $item)['average_unit_cost']);
        $this->assertSame([], $this->reconcile());
    }

    public function test_without_credited_invoices_the_price_goes_to_the_default_warehouse(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201);

        $this->creditNote([$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.warehouse_id', $this->defaultWarehouseId());

        $this->assertSame(['quantity' => '5000.0000', 'average_unit_cost' => '21.600000'], $this->balance($item));
    }

    public function test_with_the_goods_gone_the_whole_credit_stays_unabsorbed(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');
        $this->consume([$this->stockLine($item, '5000')])->assertStatus(201);

        $this->creditNote([$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.absorbed', '0.0000')
            ->assertJsonPath('lines.0.price_credit.unabsorbed', '12000.0000');

        $this->assertSame([], $this->reconcile());
    }

    public function test_with_part_of_the_goods_used_the_credit_is_split_by_what_remains(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');
        // 4.500 of the 5.000 ml are used: a tenth of the purchase remains.
        $this->consume([$this->stockLine($item, '4500')])->assertStatus(201);

        $this->creditNote([$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.absorbed', '1200.0000')
            ->assertJsonPath('lines.0.price_credit.unabsorbed', '10800.0000')
            ->assertJsonPath('lines.0.price_credit.departed_quantity', '4500.0000');

        // The 500 ml left cost what they would have cost with the right price: 21,60.
        $this->assertSame(['quantity' => '500.0000', 'average_unit_cost' => '21.600000'], $this->balance($item));
        $this->assertSame([], $this->reconcile());
    }

    public function test_with_two_suppliers_mixed_each_purchase_keeps_its_share(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $other = $this->provider('30-7' . random_int(1000000, 9999999) . '-1');
        // 2.000 ml at 10 and 2.000 ml at 8 from another supplier: 9 on average.
        $first = $this->invoice([$this->line($item, '4', '5000', $bottle)])->assertStatus(201)->json('id');
        $this->invoice([$this->line($item, '4', '4000', $bottle)], ['provider_id' => $other->id])->assertStatus(201);
        $this->consume([$this->stockLine($item, '3000')])->assertStatus(201);

        // The first one charged 2 too much per ml: a quarter of its 2.000 ml is still there.
        $this->creditNote([$this->line($item, '4', '1000', $bottle) + ['credit_effect' => 'PRICE']], [$first])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.absorbed', '1000.0000')
            ->assertJsonPath('lines.0.price_credit.unabsorbed', '3000.0000')
            ->assertJsonPath('lines.0.price_credit.departed_quantity', '1500.0000');

        // What the 1.000 ml left would cost had the first supplier charged 8: 8.
        $this->assertSame(['quantity' => '1000.0000', 'average_unit_cost' => '8.000000'], $this->balance($item));
        $this->assertSame([], $this->reconcile());
    }

    public function test_a_later_purchase_does_not_bring_back_what_already_left(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '4', '5000', $bottle)])->assertStatus(201)->json('id');
        $this->consume([$this->stockLine($item, '1800')])->assertStatus(201);
        $this->invoice([$this->line($item, '6', '5000', $bottle)])->assertStatus(201);

        // 200 of the credited 2.000 ml remain, whatever came in afterwards.
        $this->creditNote([$this->line($item, '4', '1000', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.absorbed', '400.0000')
            ->assertJsonPath('lines.0.price_credit.unabsorbed', '3600.0000');
    }

    public function test_a_reversed_consumption_took_nothing_away(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '4', '5000', $bottle)])->assertStatus(201)->json('id');
        $used = $this->consume([$this->stockLine($item, '1000')])->assertStatus(201)->json('id');
        $this->reverse($used)->assertStatus(201);

        $this->creditNote([$this->line($item, '4', '1000', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.absorbed', '4000.0000')
            ->assertJsonPath('lines.0.price_credit.unabsorbed', null);
    }

    public function test_replaying_a_credit_note_credits_once(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');
        $key = (string) Str::uuid();
        $lines = [$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']];

        $first = $this->creditNote($lines, [$invoice], ['idempotency_key' => $key])->assertStatus(201)->json('id');
        $again = $this->creditNote($lines, [$invoice], ['idempotency_key' => $key])->assertSuccessful()->json('id');

        $this->assertSame($first, $again);
        $this->assertSame(['quantity' => '5000.0000', 'average_unit_cost' => '21.600000'], $this->balance($item));
    }

    public function test_voiding_after_a_consumption_gives_the_absorbed_value_back_to_what_remains(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');
        $note = $this->creditNote([$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)->json('id');
        // 2.500 ml leave at 21,60: 54.000 of the 108.000 remain.
        $this->consume([$this->stockLine($item, '2500')])->assertStatus(201);

        $this->apiAs('POST', "/fiscal-documents/{$note}/void", ['reason' => 'Mal cargada'])->assertOk();

        // The 12.000 the note took come back over the 2.500 ml left: (54.000 + 12.000) / 2.500.
        $this->assertSame(['quantity' => '2500.0000', 'average_unit_cost' => '26.400000'], $this->balance($item));
        $this->assertSame([], $this->reconcile());
    }

    public function test_voiding_a_mixed_note_brings_back_the_units_and_the_cost(): void
    {
        [$ivermectin, $bottle] = $this->stockedItem();
        [$vaccine, $vial] = $this->stockedItem('Vacuna J', 'DOSE', 'Frasco x 100 dosis', '100');
        $invoice = $this->invoice([
            $this->line($ivermectin, '10', '12000', $bottle),
            $this->line($vaccine, '5', '20000', $vial),
        ])->assertStatus(201)->json('id');
        $note = $this->creditNote([
            $this->line($ivermectin, '1', '12000', $bottle) + ['credit_effect' => 'RETURN'],
            $this->line($vaccine, '5', '2000', $vial) + ['credit_effect' => 'PRICE'],
        ], [$invoice])->assertStatus(201)->json('id');

        $this->apiAs('POST', "/fiscal-documents/{$note}/void", ['reason' => 'Mal cargada'])->assertOk()->assertJsonPath('status', 'VOIDED');

        $this->assertSame(['quantity' => '5000.0000', 'average_unit_cost' => '24.000000'], $this->balance($ivermectin));
        $this->assertSame(['quantity' => '500.0000', 'average_unit_cost' => '200.000000'], $this->balance($vaccine));
        $this->assertSame([], $this->reconcile());
    }

    public function test_a_letter_b_credit_note_lowers_the_cost_by_the_price_as_printed(): void
    {
        [$item, $bottle] = $this->stockedItem();
        // Letter B: the price already carries VAT, and that is the cost (no VAT to recover).
        $invoice = $this->invoice([$this->untaxed($this->line($item, '10', '14520', $bottle))], ['fiscal_document_type_id' => $this->typeId('INVOICE_B')])
            ->assertStatus(201)->json('id');

        $this->creditNote([$this->untaxed($this->line($item, '10', '1452', $bottle)) + ['credit_effect' => 'PRICE']], [$invoice], ['fiscal_document_type_id' => $this->typeId('CREDIT_NOTE_B')])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.absorbed', '14520.0000');

        // (145.200 − 14.520) / 5.000 ml.
        $this->assertSame(['quantity' => '5000.0000', 'average_unit_cost' => '26.136000'], $this->balance($item));
    }

    public function test_only_registered_invoices_of_the_same_provider_are_credited(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $bonus = $this->serviceItem('Bonificación J');
        $voided = $this->invoice([$this->line($item, '1', '100', $bottle)])->assertStatus(201)->json('id');
        $this->apiAs('POST', "/fiscal-documents/{$voided}/void", ['reason' => 'Mal cargada'])->assertOk();
        $otherNote = $this->creditNote([$this->line($bonus, '1', '10', unit: 'SERVICE')])->assertStatus(201)->json('id');
        $valid = $this->invoice([$this->line($item, '1', '100', $bottle)])->assertStatus(201)->json('id');

        $this->creditNote([$this->line($bonus, '1', '10', unit: 'SERVICE')], [$valid, $voided, $otherNote])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credited_invoice_ids.1', 'credited_invoice_ids.2'])
            ->assertJsonMissingValidationErrors('credited_invoice_ids.0');
        $this->creditNote([$this->line($bonus, '1', '10', unit: 'SERVICE')], [$valid, $valid])
            ->assertStatus(422)->assertJsonValidationErrors('credited_invoice_ids.1');
    }

    public function test_a_credit_note_credits_only_documents_of_its_own_class(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $plain = $this->untaxed($this->line($item, '1', '121', $bottle));
        $letterB = $this->invoice([$plain], ['fiscal_document_type_id' => $this->typeId('INVOICE_B')])->assertStatus(201)->json('id');

        // ARCA (wsfev1, 10040): a credit note A associates only class A documents.
        $this->creditNote([$this->line($item, '1', '10', $bottle) + ['credit_effect' => 'PRICE']], [$letterB])
            ->assertStatus(422)->assertJsonValidationErrors('credited_invoice_ids.0');
        $this->creditNote([$this->untaxed($this->line($item, '1', '10', $bottle)) + ['credit_effect' => 'PRICE']], [$letterB], ['fiscal_document_type_id' => $this->typeId('CREDIT_NOTE_B')])
            ->assertStatus(201);
    }

    public function test_the_detail_and_the_register_name_the_credited_invoices(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '1', '100', $bottle)], ['point_of_sale' => 4, 'number' => 8790])
            ->assertStatus(201)->json('id');
        $note = $this->creditNote([$this->line($item, '1', '10', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)->json('id');

        $this->apiAs('GET', "/fiscal-documents/{$note}")->assertOk()
            ->assertJsonPath('credited_invoices.0.id', $invoice)
            ->assertJsonPath('credited_invoices.0.label', 'Factura A 0004-00008790')
            ->assertJsonPath('lines.0.credit_effect', 'PRICE');
        $listed = collect($this->apiAs('GET', '/fiscal-documents?kind=CREDIT_NOTE&per_page=100')->assertOk()->json('data'))->firstWhere('id', $note);
        $this->assertSame('Factura A 0004-00008790', $listed['credited_invoices'][0]['label'] ?? null);
    }

    /** Swaps the company's default warehouse (one default per company). */
    private function makeDefault(int $warehouseId, int $previousId): void
    {
        DB::table('warehouses')->where('id', $previousId)->update(['is_default' => false]);
        DB::table('warehouses')->where('id', $warehouseId)->update(['is_default' => true]);
    }

    /** @param array<string, mixed> $line */
    private function untaxed(array $line): array
    {
        unset($line['taxes']);

        return $line;
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param list<int> $invoices
     * @param array<string, mixed> $overrides
     */
    private function creditNote(array $lines, array $invoices = [], array $overrides = []): TestResponse
    {
        return $this->invoice($lines, $overrides + [
            'fiscal_document_type_id' => $this->typeId('CREDIT_NOTE_A'),
            'credited_invoice_ids' => $invoices,
        ]);
    }
}
