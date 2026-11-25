<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanWeight;
use App\Models\EntryOrder;

/**
 * "Registrar ingreso": the DTE and the animals are already in hand, so the order is created with
 * its DTE — the head it declares — and a caravan for every animal received on the entry day, all
 * or nothing.
 */
class RegisterEntryTest extends EntryOrderTestCase
{
    public function test_an_entry_with_its_dte_is_born_completed(): void
    {
        $response = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 3, 'male_count' => 2, 'female_count' => 1]),
            'dte' => $this->registerDte([
                ...$this->animals('R', 2, 'M', 1, 185),
                ...$this->animals('Q', 1, 'H', 2, null),
            ]),
        ])->assertCreated();

        $order = $response->json('order');
        $this->assertSame('COMPLETED', $order['status']);
        $this->assertSame('REGISTERED', $order['kind']);
        $this->assertSame(3, $order['received_count']);
        $this->assertSame(3, $order['dtes'][0]['head_count']);
        $this->assertSame(3, Caravan::where('batch_id', $order['batch']['id'])->count());
        $this->assertSame(3, (int) Batch::findOrFail($order['batch']['id'])->caravans_count);
        $this->assertSame(['MANUAL'], array_values(array_unique(array_column($order['dtes'][0]['animals'], 'reception_method'))));
        $this->assertEquals(185.0, (float) Caravan::where('identification', 'EO-R-1')->value('entry_weight'));
        $this->assertSame(now()->toDateString(), Caravan::where('identification', 'EO-Q-1')->firstOrFail()->entry_date->toDateString());
        $this->assertCount(1, $order['history']);
    }

    public function test_a_registration_leaves_no_animal_of_the_dte_without_caravan(): void
    {
        $orders = EntryOrder::count();

        $response = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 3, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null]),
            'dte' => $this->registerDte($this->animals('V', 2), ['head_count' => 3]),
        ])->assertUnprocessable();

        $this->assertSame('CARAVANS_MISSING', $response->json('header_errors.0.code'));
        $this->assertSame($orders, EntryOrder::count());
        $this->assertSame(0, Caravan::where('identification', 'like', 'EO-V-%')->count());
    }

    public function test_head_that_did_not_come_off_are_declared_with_why_and_leave_an_incident(): void
    {
        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 3, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null]),
            'dte' => $this->registerDte($this->animals('V', 2), ['head_count' => 3, 'missing_head_count' => 1, 'missing_reason' => 'Murió uno en el viaje']),
        ])->assertCreated()->json('order');

        $this->assertSame(2, $order['received_count']);
        $this->assertSame(0, $order['in_transit_count']);
        $this->assertSame(1, $order['missing_count']);
        $this->assertSame(['MISSING_HEAD'], array_column($order['incidents'], 'type'));
    }

    public function test_head_declared_missing_need_their_reason(): void
    {
        $orders = EntryOrder::count();

        $response = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 3, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null]),
            'dte' => $this->registerDte($this->animals('V', 2), ['head_count' => 3, 'missing_head_count' => 1]),
        ])->assertUnprocessable();

        $this->assertContains('REASON_REQUIRED', array_column($response->json('header_errors'), 'code'));
        $this->assertSame($orders, EntryOrder::count());
    }

    public function test_more_animals_than_the_dte_declares_raise_an_incident(): void
    {
        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 2, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null]),
            'dte' => $this->registerDte($this->animals('Y', 3), ['head_count' => 2]),
        ])->assertCreated()->json('order');

        $this->assertSame('COMPLETED', $order['status']);
        $this->assertSame(3, $order['received_count']);
        $this->assertSame(['ARRIVAL_EXCESS'], array_column($order['incidents'], 'type'));
    }

    public function test_a_short_dte_can_close_the_order_incomplete_at_once(): void
    {
        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 3, 'male_count' => 2, 'female_count' => 1]),
            'dte' => $this->registerDte($this->animals('W', 2, 'M', 1)),
            'close_incomplete_reason' => 'Faltó una hembra',
        ])->assertCreated()->json('order');

        $this->assertSame('CLOSED_INCOMPLETE', $order['status']);
        $this->assertSame('Faltó una hembra', $order['closing_reason']);
        $this->assertSame(2, $order['received_count']);
        $this->assertSame(0, $order['missing_count']);
        $this->assertSame(['MISSING_DTE'], array_column($order['incidents'], 'type'));
    }

    public function test_a_registered_entry_needs_no_estimated_weight(): void
    {
        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 2, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null, 'estimated_weight' => null]),
            'dte' => $this->registerDte($this->animals('NW', 2)),
        ])->assertCreated()->json('order');

        $this->assertSame('COMPLETED', $order['status']);
        $this->assertNull(EntryOrder::findOrFail($order['id'])->estimated_weight);
        $this->assertEquals(180.0, (float) Caravan::where('identification', 'EO-NW-1')->value('entry_weight'));
    }

    public function test_a_planned_order_still_needs_the_estimated_weight(): void
    {
        $this->apiAs('POST', '/entry-orders', [
            ...$this->troop(['estimated_weight' => null]),
            'confirm' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('estimated_weight');
    }

    public function test_a_line_with_its_category_average_is_recorded_as_an_average(): void
    {
        $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 2, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null, 'estimated_weight' => null]),
            'dte' => $this->registerDte([
                ['caravana' => 'EO-AV-1', 'sex' => 'M', 'breed_position' => 1, 'weight' => 182, 'weight_is_average' => true],
                ['caravana' => 'EO-AV-2', 'sex' => 'M', 'breed_position' => 1, 'weight' => 195],
            ]),
        ])->assertCreated();

        $average = CaravanWeight::where('caravan_id', Caravan::where('identification', 'EO-AV-1')->value('id'))->where('current', true)->sole();
        $this->assertSame('AVERAGE', $average->method);
        $this->assertStringStartsWith('Peso promedio de ingreso', $average->notes);

        $single = CaravanWeight::where('caravan_id', Caravan::where('identification', 'EO-AV-2')->value('id'))->where('current', true)->sole();
        $this->assertSame('INDIVIDUAL', $single->method);
        $this->assertStringStartsWith('Pesaje de ingreso', $single->notes);
    }

    public function test_a_failing_row_leaves_nothing_behind(): void
    {
        $batches = Batch::count();
        $orders = EntryOrder::count();

        $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 2, 'male_count' => 1, 'female_count' => 1]),
            'dte' => $this->registerDte([
                ['caravana' => 'EO-OK', 'sex' => 'M', 'breed_position' => 1, 'weight' => 180],
                ['caravana' => 'EO-BAD', 'sex' => 'X', 'breed_position' => 1, 'weight' => 180],
            ]),
        ])->assertStatus(422)->assertJsonPath('row_errors.0.code', 'SEX_INVALID');

        $this->assertSame($orders, EntryOrder::count());
        $this->assertSame($batches, Batch::count());
        $this->assertSame(0, Caravan::where('identification', 'EO-OK')->count());
    }

    public function test_an_impossible_weight_is_refused_on_its_animal(): void
    {
        $orders = EntryOrder::count();

        // Two weights typed together (180 and 175) and a zero: the form tells each animal.
        $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 2, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null, 'estimated_weight' => null]),
            'dte' => $this->registerDte([
                ['caravana' => 'EO-W-1', 'sex' => 'M', 'breed_position' => 1, 'weight' => 180175],
                ['caravana' => 'EO-W-2', 'sex' => 'M', 'breed_position' => 1, 'weight' => 0],
            ]),
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => $errors['dte.animals.0.weight'][0] === 'El peso no puede superar los 2000 kg.'
                && $errors['dte.animals.1.weight'][0] === 'El peso tiene que ser mayor a cero.');

        $this->assertSame($orders, EntryOrder::count());
    }
}
