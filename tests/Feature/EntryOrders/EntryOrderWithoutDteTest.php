<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Core\Entities\EntryOrderDteEntity;
use App\Core\Interfaces\IEntryOrderRepository;
use App\Models\Caravan;
use App\Models\EntryOrder;
use App\Models\EntryOrderIncident;
use Database\Seeders\EntryOrderTestSeeder;

/**
 * The DT-e is required: every movement of bovines is covered by it (Res. SENASA 841/2025). Going on
 * without it is refused at every entry point. Head loaded "Sin DTE" before the rule stay as they
 * are: nothing is received, identified nor printed on them until the paper is attached, which is
 * still accepted in any status.
 */
class EntryOrderWithoutDteTest extends EntryOrderTestCase
{
    /**
     * Head loaded without their paper, as the data recorded before the DT-e became required: written
     * straight on the order, since no endpoint accepts it any more.
     *
     * @return array<string, mixed>
     */
    private function moveWithoutDte(int $orderId, int $headCount): array
    {
        $repository = app(IEntryOrderRepository::class);
        $order = $repository->findById($orderId, (int) $this->company->id);
        $order->recordDte(new EntryOrderDteEntity(id: null, dteNumber: null, dteDate: null, headCount: $headCount), null);
        $repository->save($order, null, null, ['dte_number' => null, 'without_dte' => true, 'head_count' => $headCount]);

        return $this->apiAs('GET', "/entry-orders/{$orderId}")->assertOk()->json();
    }

    /** @return array<string, mixed> */
    private function attach(int $orderId, int $dteId, int $headCount, string $number = 'DTE-LATE-1'): array
    {
        return $this->apiAs('PUT', "/entry-orders/{$orderId}/dtes/{$dteId}/document", [
            'dte_number' => $number,
            'dte_date' => now()->toDateString(),
            'head_count' => $headCount,
        ])->assertOk()->json('order');
    }

    public function test_the_number_and_date_are_required(): void
    {
        $order = $this->createOrder()->json('order');

        $this->apiAs('POST', "/entry-orders/{$order['id']}/dtes", ['head_count' => 40])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['dte_number', 'dte_date']);
    }

    public function test_going_on_without_dte_is_refused(): void
    {
        $order = $this->createOrder()->json('order');

        $this->apiAs('POST', "/entry-orders/{$order['id']}/dtes", ['without_dte' => true, 'head_count' => 40])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['without_dte', 'dte_number']);

        $this->assertSame('AWAITING_DTE', EntryOrder::findOrFail($order['id'])->status);
    }

    public function test_an_entry_cannot_be_registered_without_dte(): void
    {
        $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 2, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null]),
            'dte' => [
                'without_dte' => true,
                'head_count' => 2,
                'entered_at' => now()->toDateString(),
                'animals' => $this->animals('RG', 2),
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['dte.without_dte', 'dte.dte_number']);

        $this->assertSame(0, Caravan::whereIn('identification', ['EO-RG-1', 'EO-RG-2'])->count());
    }

    public function test_head_without_dte_are_not_received_until_the_paper_is_attached(): void
    {
        $order = $this->createOrder(['head_count' => 3, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null])->json('order');
        $dteId = $this->moveWithoutDte($order['id'], 3)['dtes'][0]['id'];
        $reception = [
            'method' => 'MANUAL',
            'received_at' => now()->toDateString(),
            'dte_id' => $dteId,
            'animals' => $this->animals('SD', 3),
        ];

        $this->receive($order['id'], $reception)
            ->assertStatus(422)
            ->assertJsonPath('header_errors.0.code', 'DTE_REQUIRED');
        $this->receive($order['id'], [...$reception, 'animals' => [], 'received_head_count' => 3])
            ->assertStatus(422)
            ->assertJsonPath('header_errors.0.code', 'DTE_REQUIRED');
        $this->apiAs('POST', "/entry-orders/{$order['id']}/receipt-sheets", ['dte_id' => $dteId])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DTE_REQUIRED');
        $this->assertSame(0, Caravan::where('identification', 'like', 'EO-SD-%')->count());

        $this->attach($order['id'], $dteId, 3);

        $received = $this->receive($order['id'], $reception)->assertOk()->json('order');

        $this->assertSame('COMPLETED', $received['status']);
        $this->assertFalse($received['without_dte']);
        $this->assertSame('DTE-LATE-1', Caravan::where('identification', 'EO-SD-1')->firstOrFail()->provenance_metadata['dte_number']);
    }

    public function test_a_paper_declaring_more_head_while_receiving_leaves_them_in_transit(): void
    {
        $order = $this->createOrder()->json('order');
        $dteId = $this->moveWithoutDte($order['id'], 30)['dtes'][0]['id'];

        $attached = $this->attach($order['id'], $dteId, 40);

        $this->assertSame('IN_TRANSIT', $attached['status']);
        $this->assertSame(40, $attached['in_transit_count']);
        $this->assertSame(40, $attached['with_dte_count']);
        $this->assertSame(0, $attached['open_incidents_count']);
    }

    public function test_a_number_already_used_or_a_row_with_its_paper_is_refused(): void
    {
        $order = $this->createOrder()->json('order');
        $this->loadDte($order['id'], 10, ['dte_number' => 'DTE-TAKEN']);
        $moved = $this->moveWithoutDte($order['id'], 30);
        $withoutPaper = collect($moved['dtes'])->firstWhere('dte_number', null)['id'];
        $withPaper = collect($moved['dtes'])->firstWhere('dte_number', 'DTE-TAKEN')['id'];

        $this->apiAs('PUT', "/entry-orders/{$order['id']}/dtes/{$withoutPaper}/document", [
            'dte_number' => 'dte-taken',
            'dte_date' => now()->toDateString(),
            'head_count' => 30,
        ])->assertStatus(422);

        $this->apiAs('PUT', "/entry-orders/{$order['id']}/dtes/{$withPaper}/document", [
            'dte_number' => 'DTE-OTHER',
            'dte_date' => now()->toDateString(),
            'head_count' => 10,
        ])->assertStatus(422)->assertJsonPath('code', 'DTE_ALREADY_ATTACHED');
    }

    public function test_the_seeded_order_shows_its_mark(): void
    {
        (new EntryOrderTestSeeder())->run();

        $seeded = EntryOrder::where('code', 'EN-20260928-0018')->firstOrFail();
        $order = $this->apiAs('GET', "/entry-orders/{$seeded->id}")->assertOk()->json();

        $this->assertSame('IN_TRANSIT', $order['status']);
        $this->assertTrue($order['without_dte']);
        $this->assertSame(6, $order['without_dte_head_count']);
        $this->assertNull($order['receipt_sheets'][0]['dte_number']);
    }

    public function test_closing_incomplete_with_head_without_dte_declares_them_missing_not_as_never_documented(): void
    {
        $order = $this->createOrder()->json('order');
        $this->moveWithoutDte($order['id'], 40);

        $closed = $this->apiAs('POST', "/entry-orders/{$order['id']}/close-incomplete", ['reason' => 'No vinieron'])
            ->assertOk()
            ->json();

        $this->assertSame('CLOSED_INCOMPLETE', $closed['status']);
        $this->assertSame(40, $closed['missing_count']);
        $this->assertSame(0, EntryOrderIncident::where('entry_order_id', $order['id'])->where('type', 'MISSING_DTE')->count());
    }
}
