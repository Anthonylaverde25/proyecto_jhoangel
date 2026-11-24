<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanMovement;

/**
 * Where the animals of a purchase go, declared on the order by category line and sex — with the
 * purchase or at the reception: they enter the own batches directly when they are received, and
 * only what has no destination goes to a transit batch, created at the purchase when it is named,
 * or else by the first reception that needs it, named after the order.
 */
class EntryOrderDestinationTest extends EntryOrderTestCase
{
    /**
     * 40 calves (both sexes) and 20 heifers: 25 males, 35 females.
     *
     * @param list<array<string, mixed>> $destinations
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function mixedTroop(array $destinations, array $overrides = []): array
    {
        return $this->troop([
            'categories' => [
                ['category_id' => $this->categoryId('TERNERO'), 'head_count' => 40],
                ['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 20],
            ],
            'male_count' => 25,
            'female_count' => 35,
            'destinations' => $destinations,
            ...$overrides,
        ]);
    }

    /**
     * @param array<string, mixed> $troop
     * @return \Illuminate\Testing\TestResponse
     */
    private function store(array $troop, bool $confirm = true)
    {
        return $this->apiAs('POST', '/entry-orders', [...$troop, 'confirm' => $confirm]);
    }

    public function test_a_troop_all_to_one_own_batch_has_no_transit_batch(): void
    {
        $own = $this->ownBatch('Recría Macho 2026');
        $batchesBefore = Batch::count();

        // No auction and an automatic name: there is no transit batch to name.
        $order = $this->store($this->mixedTroop(
            [$this->destination(1, $own->id), $this->destination(2, $own->id)],
            ['auction_number' => null]
        ))->assertCreated()->json('order');

        $this->assertSame('AWAITING_DTE', $order['status']);
        $this->assertNull($order['batch']);
        $this->assertFalse($order['needs_transit_batch']);
        $this->assertSame([], $order['uncovered']);
        $this->assertSame([['id' => $own->id, 'name' => 'Recría Macho 2026', 'is_transit' => false, 'rules' => ['Ternero', 'Vaquillona']]], $order['possible_batches']);
        $this->assertSame($batchesBefore, Batch::count());
    }

    public function test_calves_split_by_sex_enter_their_own_batches_directly(): void
    {
        $males = $this->ownBatch('Recría Macho 2026');
        $females = $this->ownBatch('Reposición Vaquillonas');
        $batchesBefore = Batch::count();

        $order = $this->store($this->mixedTroop([
            $this->destination(1, $males->id, 'M'),
            $this->destination(1, $females->id, 'H'),
            $this->destination(2, $females->id),
        ]))->assertCreated()->json('order');

        $this->assertNull($order['batch']);
        $this->assertSame($batchesBefore, Batch::count(), 'No transit batch is created.');
        $this->assertSame(['Ternero · machos', 'Ternero · hembras', 'Vaquillona'], array_column($order['destinations'], 'label'));

        $loaded = $this->loadDte($order['id'], 4);
        $received = $this->receiveOn($loaded, [
            ['caravana' => 'EO-DS-1', 'sex' => 'M', 'breed_position' => 1, 'weight' => 180],
            ['caravana' => 'EO-DS-2', 'sex' => 'H', 'breed_position' => 1, 'category_position' => 1, 'weight' => 170],
            ['caravana' => 'EO-DS-3', 'sex' => 'H', 'breed_position' => 2, 'category_position' => 2, 'weight' => 210],
            ['caravana' => 'EO-DS-4', 'sex' => 'M', 'breed_position' => 2, 'weight' => 190],
        ]);

        $this->assertSame(4, $received['received_count']);
        $this->assertSame(['EO-DS-1', 'EO-DS-4'], Caravan::where('batch_id', $males->id)->orderBy('identification')->pluck('identification')->all());
        $this->assertSame(['EO-DS-2', 'EO-DS-3'], Caravan::where('batch_id', $females->id)->orderBy('identification')->pluck('identification')->all());

        // The company's RENSPA operates the animal (an own batch has no farm, D21); the seller's
        // stays in its provenance.
        $caravan = Caravan::where('identification', 'EO-DS-1')->firstOrFail();
        $this->assertSame($this->company->fresh()->renspa, $caravan->renspa);
        $this->assertSame($this->provider->id, (int) $caravan->provider_id);
        $this->assertSame('01.234.5.67890/00', $caravan->provenance_metadata['origin_renspa']);
        $this->assertSame(now()->toDateString(), $caravan->provenance_metadata['assigned_to_own_batch_at']);

        // A single purchase movement, straight into the own batch.
        $movements = CaravanMovement::where('caravan_id', $caravan->id)->get();
        $this->assertCount(1, $movements);
        $this->assertSame('PURCHASE', $movements[0]->type);
        $this->assertSame($males->id, (int) $movements[0]->to_batch_id);
        $this->assertNull($movements[0]->from_batch_id);
        $this->assertSame('01.234.5.67890/00', $movements[0]->from_renspa);

        $this->assertSame(2, (int) $males->fresh()->caravans_count);
        $this->assertSame(2, (int) $females->fresh()->caravans_count);

        // The order tells where each animal is today.
        $detail = $this->apiAs('GET', "/entry-orders/{$order['id']}")->json();
        $current = array_column(array_column($detail['dtes'][0]['animals'], 'current_batch'), 'name');
        $this->assertSame(['Recría Macho 2026', 'Reposición Vaquillonas', 'Reposición Vaquillonas', 'Recría Macho 2026'], $current);
    }

    public function test_what_has_no_destination_goes_to_a_transit_batch(): void
    {
        $males = $this->ownBatch('Recría Macho 2026');

        // Only the male calves have a destination: female calves and heifers go to the transit batch,
        // named with the purchase (from the auction), so it is created now.
        $order = $this->store($this->mixedTroop([$this->destination(1, $males->id, 'M')]))->assertCreated()->json('order');

        $this->assertNotNull($order['batch']);
        $this->assertTrue($order['needs_transit_batch']);
        $this->assertSame([['category_position' => 1, 'breed_position' => null, 'sex' => 'H'], ['category_position' => 2, 'breed_position' => null, 'sex' => 'H']], $order['uncovered']);

        $loaded = $this->loadDte($order['id'], 2);
        $this->receiveOn($loaded, [
            ['caravana' => 'EO-TR-1', 'sex' => 'M', 'breed_position' => 1],
            ['caravana' => 'EO-TR-2', 'sex' => 'H', 'breed_position' => 1, 'category_position' => 1],
        ]);

        $this->assertSame($males->id, (int) Caravan::where('identification', 'EO-TR-1')->value('batch_id'));
        $this->assertSame($order['batch']['id'], (int) Caravan::where('identification', 'EO-TR-2')->value('batch_id'));
        // In the transit batch the animal keeps the seller's RENSPA until it is assigned.
        $this->assertSame('01.234.5.67890/00', Caravan::where('identification', 'EO-TR-2')->value('renspa'));
    }

    public function test_a_line_is_split_by_sex_only_when_it_can_be(): void
    {
        $batch = $this->ownBatch('Reposición');

        $this->store($this->mixedTroop([$this->destination(2, $batch->id, 'H')]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_SEX_NOT_SPLITTABLE');

        $this->store($this->mixedTroop([$this->destination(1, $batch->id), $this->destination(1, $batch->id, 'M')]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_SCOPE_CONFLICT');

        // A troop of one sex: its calves cannot be split either.
        $this->store($this->troop(['sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null, 'destinations' => [$this->destination(1, $batch->id, 'M')]]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_SEX_NOT_SPLITTABLE');
    }

    public function test_a_destination_is_an_own_active_batch(): void
    {
        $external = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote del vendedor', 'farm_id' => $this->farm->id, 'is_active' => true]);
        $closed = $this->ownBatch('Lote cerrado', false);

        $this->store($this->mixedTroop([$this->destination(1, $external->id)]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_NOT_OWN');

        $this->store($this->mixedTroop([$this->destination(1, $closed->id)]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_INACTIVE');
    }

    public function test_a_destination_closed_after_the_purchase_stops_the_reception(): void
    {
        $own = $this->ownBatch('Recría 2026');
        $order = $this->store($this->mixedTroop([$this->destination(1, $own->id), $this->destination(2, $own->id)]))->json('order');
        $loaded = $this->loadDte($order['id'], 1);

        $own->update(['is_active' => false]);

        $this->receive($order['id'], ['dte_id' => $loaded['dtes'][0]['id'], 'animals' => [['caravana' => 'EO-CL-1', 'sex' => 'M', 'breed_position' => 1]]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_UNAVAILABLE');

        $this->assertSame(0, Caravan::where('identification', 'EO-CL-1')->count());
    }

    public function test_redistributing_moves_only_what_arrives_afterwards(): void
    {
        $first = $this->ownBatch('Recría A');
        $second = $this->ownBatch('Recría B');
        $order = $this->store($this->mixedTroop([$this->destination(1, $first->id), $this->destination(2, $first->id)]))->json('order');
        $loaded = $this->loadDte($order['id'], 2);
        $this->receiveOn($loaded, [['caravana' => 'EO-RD-1', 'sex' => 'M', 'breed_position' => 1]]);

        $redistributed = $this->apiAs('PUT', "/entry-orders/{$order['id']}/destinations", [
            'destinations' => [$this->destination(1, $second->id), $this->destination(2, $second->id)],
        ])->assertOk()->json('order');

        $this->assertSame([$second->id, $second->id], array_column(array_column($redistributed['destinations'], 'batch'), 'id'));
        $this->receiveOn($redistributed, [['caravana' => 'EO-RD-2', 'sex' => 'M', 'breed_position' => 1]]);

        $this->assertSame($first->id, (int) Caravan::where('identification', 'EO-RD-1')->value('batch_id'));
        $this->assertSame($second->id, (int) Caravan::where('identification', 'EO-RD-2')->value('batch_id'));
    }

    public function test_leaving_animals_without_destination_creates_the_transit_batch(): void
    {
        $own = $this->ownBatch('Recría 2026');
        // Without an auction there is no name composed for a transit batch.
        $order = $this->store($this->mixedTroop([$this->destination(1, $own->id), $this->destination(2, $own->id)], ['auction_number' => null]))->json('order');
        $this->assertNull($order['batch_name']);

        // Unnamed, the transit batch waits for the reception that needs it.
        $unnamed = $this->apiAs('PUT', "/entry-orders/{$order['id']}/destinations", ['destinations' => [$this->destination(1, $own->id)]])
            ->assertOk()
            ->json('order');
        $this->assertNull($unnamed['batch']);
        $this->assertTrue($unnamed['needs_transit_batch']);

        // Named, it is created at once.
        $redistributed = $this->apiAs('PUT', "/entry-orders/{$order['id']}/destinations", [
            'destinations' => [$this->destination(1, $own->id)],
            'transit_batch_name' => 'Tránsito vaquillonas',
        ])->assertOk()->json('order');

        $this->assertSame('Tránsito vaquillonas', $redistributed['batch']['name']);
        $this->assertTrue($redistributed['needs_transit_batch']);
    }

    public function test_the_destination_can_be_left_to_the_reception(): void
    {
        $males = $this->ownBatch('Recría Machos');
        $females = $this->ownBatch('Recría Hembras');
        $batchesBefore = Batch::count();

        // "Definir al recibir": no destination and no name, and no transit batch is created yet.
        $order = $this->store($this->mixedTroop([], ['auction_number' => null]))->assertCreated()->json('order');
        $this->assertSame('AWAITING_DTE', $order['status']);
        $this->assertNull($order['batch']);
        $this->assertSame($batchesBefore, Batch::count());

        // The reception decides: calves by sex, heifers with the females. It becomes the order's distribution.
        $loaded = $this->loadDte($order['id'], 3);
        $received = $this->receiveOn($loaded, [
            ['caravana' => 'EO-DR-1', 'sex' => 'M', 'breed_position' => 1],
            ['caravana' => 'EO-DR-2', 'sex' => 'H', 'breed_position' => 1, 'category_position' => 1],
            ['caravana' => 'EO-DR-3', 'sex' => 'H', 'breed_position' => 1, 'category_position' => 2],
        ], 0, ['destinations' => [
            $this->destination(1, $males->id, 'M'),
            $this->destination(1, $females->id, 'H'),
            $this->destination(2, $females->id),
        ]]);

        $this->assertSame($males->id, (int) Caravan::where('identification', 'EO-DR-1')->value('batch_id'));
        $this->assertSame($females->id, (int) Caravan::where('identification', 'EO-DR-2')->value('batch_id'));
        $this->assertSame($females->id, (int) Caravan::where('identification', 'EO-DR-3')->value('batch_id'));
        $this->assertCount(3, $received['destinations']);
        $this->assertNull($received['batch']);
        $this->assertSame($batchesBefore, Batch::count());
    }

    public function test_the_first_reception_that_needs_the_transit_batch_creates_it_after_the_order(): void
    {
        $males = $this->ownBatch('Recría Machos');
        $order = $this->store($this->mixedTroop([$this->destination(1, $males->id, 'M')], ['auction_number' => null]))->json('order');
        $this->assertNull($order['batch']);

        // By count: the head without destination are declared for the transit batch, which does not exist yet.
        $loaded = $this->loadDte($order['id'], 5);
        $received = $this->receive($order['id'], [
            'dte_id' => $loaded['dtes'][0]['id'],
            'received_head_count' => 5,
            'heads_by_batch' => [
                ['batch_id' => $males->id, 'head_count' => 2],
                ['batch_id' => null, 'head_count' => 3],
            ],
        ])->assertOk()->json('order');

        $this->assertSame("Tránsito {$order['code']}", $received['batch']['name']);
        $pending = [];
        foreach ($received['dtes'][0]['pending_by_batch'] as $line) {
            $pending[$line['batch']['id']] = $line['head_count'];
        }
        $this->assertSame([$males->id => 2, $received['batch']['id'] => 3], $pending);

        // A caravan of a female calf identifies one of those head, in the transit batch.
        $this->receiveOn($received, [['caravana' => 'EO-TB-1', 'sex' => 'H', 'breed_position' => 1, 'category_position' => 1]]);
        $this->assertSame($received['batch']['id'], (int) Caravan::where('identification', 'EO-TB-1')->value('batch_id'));
    }

    public function test_the_reception_distributes_by_animal_even_one_category(): void
    {
        $rearing = $this->ownBatch('Recría Machos');
        $fattening = $this->ownBatch('Invernada');
        // One line, one sex: no rule can split it. The chute decides animal by animal.
        $order = $this->store($this->troop(['sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null, 'auction_number' => null, 'destinations' => []]))->json('order');
        $loaded = $this->loadDte($order['id'], 4);

        $received = $this->receive($order['id'], [
            'dte_id' => $loaded['dtes'][0]['id'],
            'received_head_count' => 4,
            'animals' => [
                ['caravana' => 'EO-PA-1', 'breed_position' => 1, 'batch_id' => $rearing->id],
                ['caravana' => 'EO-PA-2', 'breed_position' => 1, 'batch_id' => $fattening->id],
            ],
            // The caravans' batches plus the two head without caravan: one to each batch.
            'heads_by_batch' => [
                ['batch_id' => $rearing->id, 'head_count' => 2],
                ['batch_id' => $fattening->id, 'head_count' => 2],
            ],
        ])->assertOk()->json('order');

        $this->assertSame($rearing->id, (int) Caravan::where('identification', 'EO-PA-1')->value('batch_id'));
        $this->assertSame($fattening->id, (int) Caravan::where('identification', 'EO-PA-2')->value('batch_id'));
        // Distributed by animal is not a rule: the order keeps no destination, and needs no transit batch.
        $this->assertSame([], $received['destinations']);
        $this->assertNull($received['batch']);

        // Identifying later, each caravan says which of the batches its head went to.
        $this->receiveOn($received, [['caravana' => 'EO-PA-3', 'breed_position' => 1, 'batch_id' => $fattening->id]]);
        $this->assertSame($fattening->id, (int) Caravan::where('identification', 'EO-PA-3')->value('batch_id'));

        // A batch the reception names is checked like any destination.
        $closed = $this->ownBatch('Cerrado', false);
        $this->receive($order['id'], [
            'dte_id' => $loaded['dtes'][0]['id'],
            'animals' => [['caravana' => 'EO-PA-4', 'breed_position' => 1, 'batch_id' => $closed->id]],
        ])->assertStatus(422)->assertJsonPath('code', 'DESTINATION_INACTIVE');
    }

    public function test_an_animal_sent_to_transit_by_choice_creates_it(): void
    {
        $own = $this->ownBatch('Recría Machos');
        $order = $this->store($this->troop(['sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null, 'auction_number' => null, 'destinations' => [$this->destination(1, $own->id)]]))->json('order');
        $this->assertNull($order['batch']);
        $loaded = $this->loadDte($order['id'], 2);

        $received = $this->receiveOn($loaded, [
            ['caravana' => 'EO-TC-1', 'breed_position' => 1],
            ['caravana' => 'EO-TC-2', 'breed_position' => 1, 'to_transit' => true],
        ]);

        $this->assertSame($own->id, (int) Caravan::where('identification', 'EO-TC-1')->value('batch_id'));
        $this->assertSame("Tránsito {$order['code']}", $received['batch']['name']);
        $this->assertSame($received['batch']['id'], (int) Caravan::where('identification', 'EO-TC-2')->value('batch_id'));
    }

    public function test_an_administrative_batch_is_not_a_destination(): void
    {
        $type = BatchType::firstOrCreate(['code' => 'INTERNAL_DEATH'], ['name' => 'Internal Death', 'is_active' => true, 'is_selectable' => true]);
        $deaths = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote de Muertes', 'farm_id' => null, 'is_active' => true, 'batch_type_id' => $type->id]);

        $this->store($this->mixedTroop([$this->destination(1, $deaths->id)]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_NOT_PRODUCTIVE');
    }

    public function test_a_draft_that_stops_being_mixed_drops_the_destination_of_the_sex_it_no_longer_brings(): void
    {
        $males = $this->ownBatch('Machos');
        $females = $this->ownBatch('Hembras');
        $draft = $this->store($this->troop([
            'destinations' => [$this->destination(1, $males->id, 'M'), $this->destination(1, $females->id, 'H')],
        ]), false)->assertCreated()->json('order');

        $result = $this->apiAs('PUT', "/entry-orders/{$draft['id']}", [
            ...$this->troop([
                'sex_composition' => 'MALE',
                'male_count' => null,
                'female_count' => null,
                'destinations' => [$this->destination(1, $males->id, 'M'), $this->destination(1, $females->id, 'H')],
            ]),
            'confirm' => false,
        ])->assertOk()->json();

        // The rule of the males becomes the rule of the whole line; the one of the females is gone.
        $this->assertSame([['category_position' => 1, 'breed_position' => null, 'sex_scope' => 'ALL', 'batch' => ['id' => $males->id, 'name' => 'Machos'], 'label' => 'Ternero']], $result['order']['destinations']);
        $this->assertSame('DESTINATION_RULES_DROPPED', $result['warnings'][0]['code']);
    }

    public function test_cancelling_an_order_without_transit_batch_leaves_the_own_batches_alone(): void
    {
        $own = $this->ownBatch('Recría 2026');
        $order = $this->store($this->mixedTroop([$this->destination(1, $own->id), $this->destination(2, $own->id)]))->json('order');

        $this->apiAs('POST', "/entry-orders/{$order['id']}/cancel", ['reason' => 'No se concretó'])->assertOk();

        $this->assertTrue((bool) $own->fresh()->is_active);
    }

    public function test_registering_an_entry_routes_its_animals_in_one_step(): void
    {
        $own = $this->ownBatch('Recría 2026');

        $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop([
                'head_count' => 2,
                'sex_composition' => 'MALE',
                'male_count' => null,
                'female_count' => null,
                'auction_number' => null,
                'destinations' => [$this->destination(1, $own->id)],
            ]),
            'dte' => $this->registerDte($this->animals('RG', 2)),
        ])->assertCreated()->assertJsonPath('order.batch', null);

        $this->assertSame(2, Caravan::where('batch_id', $own->id)->count());
    }

    public function test_an_own_batch_lists_the_purchases_that_bring_animals_to_it(): void
    {
        $males = $this->ownBatch('Recría Macho 2026');
        $females = $this->ownBatch('Reposición Vaquillonas');
        $order = $this->store($this->mixedTroop([
            $this->destination(1, $males->id, 'M'),
            $this->destination(1, $females->id, 'H'),
            $this->destination(2, $females->id),
        ]))->json('order');

        $incoming = $this->apiAs('GET', "/batches/{$females->id}")->json('incoming_entry_orders');

        $this->assertCount(1, $incoming);
        $this->assertSame($order['code'], $incoming[0]['code']);
        $this->assertSame(['Ternero · hembras', 'Vaquillona'], $incoming[0]['rules']);
        $this->assertFalse($incoming[0]['single_destination']);
    }
}
