<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Caravan;

/**
 * "Registrar viaje": a purchase comes in several trucks, each with its DTE. The first registers the
 * purchase; every other truck is registered on the same order, its DTE and every caravan at once.
 */
class RegisterEntryTripTest extends EntryOrderTestCase
{
    /**
     * A purchase of 10 males registered with its first truck: a DTE of 5 and their 5 caravans.
     *
     * @return array<string, mixed>
     */
    private function firstTrip(): array
    {
        return $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 10, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null]),
            'dte' => $this->registerDte($this->animals('A', 5), ['dte_number' => 'TRIP-1']),
        ])->assertCreated()->json('order');
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function trip(array $animals, array $overrides = []): array
    {
        return [
            'dte' => ['dte_number' => 'TRIP-2', 'dte_date' => now()->toDateString(), 'head_count' => 5],
            'received_at' => now()->toDateString(),
            'animals' => $animals,
            ...$overrides,
        ];
    }

    public function test_the_first_truck_leaves_the_purchase_waiting_for_the_next(): void
    {
        $order = $this->firstTrip();

        $this->assertSame('AWAITING_DTE', $order['status']);
        $this->assertSame(5, $order['received_count']);
        $this->assertSame(0, $order['in_transit_count']);
    }

    public function test_the_second_truck_is_registered_on_the_same_order(): void
    {
        $first = $this->firstTrip();

        $order = $this->apiAs('POST', "/entry-orders/{$first['id']}/trips", $this->trip($this->animals('B', 5)))->assertOk()->json('order');

        $this->assertSame($first['id'], $order['id']);
        $this->assertSame('COMPLETED', $order['status']);
        $this->assertSame(10, $order['received_count']);
        $this->assertSame(['TRIP-1', 'TRIP-2'], array_column($order['dtes'], 'dte_number'));
        $this->assertSame(10, Caravan::where('batch_id', $order['batch']['id'])->count());
    }

    public function test_a_dte_already_loaded_gets_its_caravans(): void
    {
        $first = $this->firstTrip();
        $loaded = $this->loadDte($first['id'], 5, ['dte_number' => 'TRIP-2']);
        $dteId = collect($loaded['dtes'])->firstWhere('dte_number', 'TRIP-2')['id'];

        $order = $this->apiAs('POST', "/entry-orders/{$first['id']}/trips", [
            'dte_id' => $dteId,
            'received_at' => now()->toDateString(),
            'animals' => $this->animals('B', 5),
        ])->assertOk()->json('order');

        $this->assertSame('COMPLETED', $order['status']);
        $this->assertCount(2, $order['dtes']);
    }

    public function test_a_trip_leaves_no_animal_without_caravan_and_nothing_is_kept(): void
    {
        $first = $this->firstTrip();

        $response = $this->apiAs('POST', "/entry-orders/{$first['id']}/trips", $this->trip($this->animals('B', 4)))->assertUnprocessable();

        $this->assertSame('CARAVANS_MISSING', $response->json('header_errors.0.code'));
        $order = $this->apiAs('GET', "/entry-orders/{$first['id']}")->json();
        $this->assertSame('AWAITING_DTE', $order['status']);
        $this->assertCount(1, $order['dtes']);
        $this->assertSame(0, Caravan::where('identification', 'like', 'EO-B-%')->count());
    }

    public function test_head_that_did_not_come_off_the_trip_leave_an_incident(): void
    {
        $first = $this->firstTrip();

        $order = $this->apiAs('POST', "/entry-orders/{$first['id']}/trips", $this->trip($this->animals('B', 4), [
            'missing_head_count' => 1,
            'reason' => 'Se murió en el camión',
        ]))->assertOk()->json('order');

        $this->assertSame(9, $order['received_count']);
        $this->assertSame(0, $order['in_transit_count']);
        $this->assertSame(['MISSING_HEAD'], array_column($order['incidents'], 'type'));
    }
}
