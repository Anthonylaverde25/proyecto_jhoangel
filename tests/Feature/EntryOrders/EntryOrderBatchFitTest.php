<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;

/**
 * A purchase never stops at the reception because of where an animal should go: a caravan whose
 * destination batch type does not receive its category goes to the transit batch, with a warning,
 * and is assigned later to a batch that receives it.
 */
class EntryOrderBatchFitTest extends EntryOrderTestCase
{
    public function test_a_heifer_destined_to_novillitos_stays_in_transit_with_a_warning(): void
    {
        $steers = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Novillitos 2026',
            'farm_id' => null,
            'is_active' => true,
            'batch_type_id' => BatchType::where('code', 'GROWING_STEERS')->value('id'),
        ]);
        $general = $this->ownBatch('Recría Terneros 2026');

        $order = $this->apiAs('POST', '/entry-orders', [...$this->troop([
            'categories' => [
                ['category_id' => $this->categoryId('TERNERO'), 'head_count' => 2],
                ['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 1],
            ],
            'male_count' => 2,
            'female_count' => 1,
            'destinations' => [$this->destination(1, $general->id), $this->destination(2, $steers->id)],
        ]), 'confirm' => true])->assertCreated()->json('order');

        $loaded = $this->loadDte($order['id'], 3);
        $response = $this->receive($loaded['id'], ['dte_id' => $loaded['dtes'][0]['id'], 'animals' => [
            ['caravana' => 'EO-FT-1', 'sex' => 'M', 'breed_position' => 1, 'category_position' => 1, 'weight' => 180],
            ['caravana' => 'EO-FT-2', 'sex' => 'M', 'breed_position' => 1, 'category_position' => 1, 'weight' => 185],
            ['caravana' => 'EO-FT-3', 'sex' => 'H', 'breed_position' => 1, 'category_position' => 2, 'weight' => 230],
        ]])->assertOk();

        $this->assertContains('BATCH_DOES_NOT_TAKE_CATEGORY', array_column($response->json('warnings'), 'code'));

        $heifer = Caravan::where('identification', 'EO-FT-3')->firstOrFail();
        $this->assertNotSame($steers->id, (int) $heifer->batch_id);
        $this->assertSame((int) $response->json('order.batch.id'), (int) $heifer->batch_id, 'The heifer waits in the transit batch.');
        $this->assertSame($general->id, (int) Caravan::where('identification', 'EO-FT-1')->value('batch_id'));
        $this->assertSame(0, Caravan::where('batch_id', $steers->id)->count());
    }
}
