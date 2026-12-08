<?php

declare(strict_types=1);

namespace Tests\Feature\FiscalDocuments;

use Tests\Feature\Stock\StockTestCase;

/**
 * Delivery J (H2): a credit note says per stocked line whether the goods went back (RETURN) or only
 * the price changed (PRICE). A PRICE line moves nothing and lowers the average; what the stock cannot
 * take stays unabsorbed. A credit note may credit several invoices (RG 4540/2019 art. 3).
 *
 * Ivermectin is counted in ml, bought in 500 ml bottles: 10 bottles at $ 12.000 is 5.000 ml at $ 24.
 */
class CreditNotePriceOnlyTest extends StockTestCase
{
    public function test_a_price_only_line_lowers_the_average_without_moving_stock(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');

        $note = $this->creditNote([$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.credit_effect', 'PRICE')
            ->assertJsonPath('lines.0.price_credit.absorbed', '12000.0000')
            ->assertJsonPath('lines.0.price_credit.unabsorbed', null);
        // Its own operation, apart from the stock movement of the document (that one moves units).
        $this->assertNotNull($note->json('lines.0.price_credit.operation.number'));

        // 120.000 − 12.000 over the same 5.000 ml.
        $this->assertSame(['quantity' => '5000.0000', 'average_unit_cost' => '21.600000'], $this->balance($item));
        $this->apiAs('GET', '/item-documents/' . $note->json('stock_operation.id'))->assertOk()
            ->assertJsonPath('type', 'PRICE_CREDIT')
            ->assertJsonPath('lines.0.movement.direction', 0);
    }

    public function test_one_credit_note_returns_one_article_and_lowers_the_price_of_another(): void
    {
        [$ivermectin, $bottle] = $this->stockedItem();
        [$vaccine, $vial] = $this->stockedItem('Vacuna test', 'DOSE', 'Frasco x 100 dosis', '100');
        $invoice = $this->invoice([
            $this->line($ivermectin, '10', '12000', $bottle),
            $this->line($vaccine, '5', '20000', $vial),
        ])->assertStatus(201)->json('id');

        $note = $this->creditNote([
            $this->line($ivermectin, '1', '12000', $bottle) + ['credit_effect' => 'RETURN'],
            $this->line($vaccine, '5', '2000', $vial) + ['credit_effect' => 'PRICE'],
        ], [$invoice])->assertStatus(201);

        // H2-F3: both operations are listed, the return and the price credit.
        $this->assertSame(
            ['RETURN_TO_PROVIDER', 'PRICE_CREDIT'],
            array_column($note->json('stock_operations'), 'type'),
        );
        $this->apiAs('GET', '/fiscal-documents/' . $note->json('id'))->assertOk()->assertJsonCount(2, 'stock_operations');

        // The bottle left at the average; the vaccine stays, 10.000 cheaper over 500 doses.
        $this->assertSame(['quantity' => '4500.0000', 'average_unit_cost' => '24.000000'], $this->balance($ivermectin));
        $this->assertSame(['quantity' => '500.0000', 'average_unit_cost' => '180.000000'], $this->balance($vaccine));
    }

    public function test_a_return_leaves_at_the_credited_price_and_re_averages_the_rest(): void
    {
        // H2-F5: 10 bottles at 12.000 (24 / ml) and 10 at 10.000 (20 / ml): 10.000 ml at 22.
        [$item, $bottle] = $this->stockedItem();
        $first = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');
        $this->invoice([$this->line($item, '10', '10000', $bottle)])->assertStatus(201);

        $note = $this->creditNote([$this->line($item, '1', '12000', $bottle) + ['credit_effect' => 'RETURN']], [$first])
            ->assertStatus(201);

        // The bottle undoes its purchase: 12.000 out, 220.000 − 12.000 = 208.000 over 9.500 ml.
        $this->assertSame(['quantity' => '9500.0000', 'average_unit_cost' => '21.894737'], $this->balance($item));
        $operation = $note->json('stock_operations.0.id');
        $this->apiAs('GET', "/item-documents/{$operation}")->assertOk()
            ->assertJsonPath('type', 'RETURN_TO_PROVIDER')
            ->assertJsonPath('lines.0.total_cost', '12000.0000');

        // Voiding it brings the bottle back at the same cost: the average is 22 again.
        $this->apiAs('POST', '/fiscal-documents/' . $note->json('id') . '/void', ['reason' => 'Mal cargada'])->assertOk();
        $this->assertSame(['quantity' => '10000.0000', 'average_unit_cost' => '22.000000'], $this->balance($item));
    }

    public function test_a_return_that_empties_the_stock_leaves_at_the_average(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '1', '10000', $bottle)])->assertStatus(201)->json('id');

        // The provider credits more than the bottle is worth: nothing would be left to carry the difference.
        $this->creditNote([$this->line($item, '1', '12000', $bottle) + ['credit_effect' => 'RETURN']], [$invoice])
            ->assertStatus(201);

        $this->assertSame(['quantity' => '0.0000', 'average_unit_cost' => '20.000000'], $this->balance($item));
    }

    public function test_what_the_stock_cannot_take_stays_unabsorbed(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '1', '10000', $bottle)])->assertStatus(201)->json('id');

        $this->creditNote([$this->line($item, '1', '15000', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)
            ->assertJsonPath('lines.0.price_credit.absorbed', '10000.0000')
            ->assertJsonPath('lines.0.price_credit.unabsorbed', '5000.0000');

        $this->assertSame(['quantity' => '500.0000', 'average_unit_cost' => '0.000000'], $this->balance($item));
    }

    public function test_voiding_the_credit_note_gives_the_cost_back(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $invoice = $this->invoice([$this->line($item, '10', '12000', $bottle)])->assertStatus(201)->json('id');
        $note = $this->creditNote([$this->line($item, '10', '1200', $bottle) + ['credit_effect' => 'PRICE']], [$invoice])
            ->assertStatus(201)->json('id');

        $this->apiAs('POST', "/fiscal-documents/{$note}/void", ['reason' => 'Mal cargada'])->assertOk();

        $this->assertSame(['quantity' => '5000.0000', 'average_unit_cost' => '24.000000'], $this->balance($item));
    }

    public function test_a_stocked_line_of_a_credit_note_must_say_what_it_does(): void
    {
        [$item, $bottle] = $this->stockedItem();

        $this->creditNote([$this->line($item, '1', '100', $bottle)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lines.0.credit_effect');
    }

    public function test_only_a_stocked_line_of_a_credit_note_carries_an_effect(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $service = $this->serviceItem();

        $this->invoice([$this->line($item, '1', '100', $bottle) + ['credit_effect' => 'PRICE']])
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.credit_effect');
        $this->creditNote([$this->line($service, '1', '100', unit: 'SERVICE') + ['credit_effect' => 'PRICE']])
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.credit_effect');
    }

    public function test_a_credit_note_credits_several_invoices_or_none(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $first = $this->invoice([$this->line($item, '2', '100', $bottle)])->assertStatus(201)->json('id');
        $second = $this->invoice([$this->line($item, '2', '100', $bottle)])->assertStatus(201)->json('id');
        $bonus = $this->serviceItem('Bonificación test');

        $this->creditNote([$this->line($bonus, '1', '30', unit: 'SERVICE')], [$first, $second])
            ->assertStatus(201)
            ->assertJsonCount(2, 'credited_invoices')
            ->assertJsonPath('credited_invoices.0.id', $first);
        $this->creditNote([$this->line($bonus, '1', '30', unit: 'SERVICE')])
            ->assertStatus(201)
            ->assertJsonCount(0, 'credited_invoices');
    }

    public function test_an_invoice_does_not_credit_invoices(): void
    {
        [$item, $bottle] = $this->stockedItem();
        $first = $this->invoice([$this->line($item, '2', '100', $bottle)])->assertStatus(201)->json('id');

        $this->invoice([$this->line($item, '1', '100', $bottle)], ['credited_invoice_ids' => [$first]])
            ->assertStatus(422)->assertJsonValidationErrors('credited_invoice_ids');
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param list<int> $invoices
     */
    private function creditNote(array $lines, array $invoices = []): \Illuminate\Testing\TestResponse
    {
        return $this->invoice($lines, [
            'fiscal_document_type_id' => $this->typeId('CREDIT_NOTE_A'),
            'credited_invoice_ids' => $invoices,
        ]);
    }
}
