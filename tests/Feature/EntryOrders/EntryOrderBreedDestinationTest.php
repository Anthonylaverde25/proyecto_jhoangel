<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Batch;
use App\Models\Caravan;

/**
 * Where the animals go, by breed within a category line: "the Angus heifers here, the Hereford
 * heifers there, the cows elsewhere". A caravan goes to the rule of its line and breed; one of the
 * line that comes without a breed of it goes to the transit batch, created by that reception.
 */
class EntryOrderBreedDestinationTest extends EntryOrderTestCase
{
    /**
     * Four heifers (two Angus, two Hereford) and two cows (Braford), all females.
     *
     * @param list<array<string, mixed>> $destinations
     * @return array<string, mixed>
     */
    private function heifersAndCows(array $destinations): array
    {
        return $this->troop([
            'categories' => [
                ['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 4],
                ['category_id' => $this->categoryId('VACA'), 'head_count' => 2],
            ],
            'sex_composition' => 'FEMALE',
            'male_count' => null,
            'female_count' => null,
            'auction_number' => null,
            'estimated_weight' => null,
            'breeds' => [
                ['breed_id' => $this->breedId('Angus'), 'color_id' => $this->colorId('Negro'), 'category_position' => 1, 'head_count' => 2],
                ['breed_id' => $this->breedId('Hereford'), 'color_id' => $this->colorId('Pampa'), 'category_position' => 1, 'head_count' => 2],
                ['breed_id' => $this->breedId('Braford'), 'color_id' => $this->colorId('Colorado'), 'category_position' => 2],
            ],
            'destinations' => $destinations,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function byBreed(int $position, int $breed, int $batchId, string $sex = 'ALL'): array
    {
        return [...$this->destination($position, $batchId, $sex), 'breed_position' => $breed];
    }

    /**
     * @return array<string, mixed>
     */
    private function animal(string $tag, int $category, ?int $breed): array
    {
        return ['caravana' => $tag, 'sex' => null, 'category_position' => $category, 'breed_position' => $breed, 'weight' => null];
    }

    public function test_each_breed_of_a_line_enters_its_own_batch(): void
    {
        $angus = $this->ownBatch('Vaquillonas Angus');
        $hereford = $this->ownBatch('Vaquillonas Hereford');
        $cows = $this->ownBatch('Vacas de cría');
        $batchesBefore = Batch::count();

        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->heifersAndCows([
                $this->byBreed(1, 1, $angus->id),
                $this->byBreed(1, 2, $hereford->id),
                $this->destination(2, $cows->id),
            ]),
            'dte' => $this->registerDte([
                $this->animal('EO-BD-1', 1, 1),
                $this->animal('EO-BD-2', 1, 1),
                $this->animal('EO-BD-3', 1, 2),
                $this->animal('EO-BD-4', 1, 2),
                $this->animal('EO-BD-5', 2, 3),
                $this->animal('EO-BD-6', 2, 3),
            ]),
        ])->assertCreated()->json('order');

        $this->assertNull($order['batch']);
        $this->assertFalse($order['needs_transit_batch']);
        $this->assertSame(['Vaquillona · Angus Negro', 'Vaquillona · Hereford Pampa', 'Vaca Adulta'], array_column($order['destinations'], 'label'));
        $this->assertSame([1, 2, null], array_column($order['destinations'], 'breed_position'));
        $this->assertSame($batchesBefore, Batch::count());
        $this->assertEqualsCanonicalizing(['EO-BD-1', 'EO-BD-2'], Caravan::where('batch_id', $angus->id)->pluck('identification')->all());
        $this->assertEqualsCanonicalizing(['EO-BD-3', 'EO-BD-4'], Caravan::where('batch_id', $hereford->id)->pluck('identification')->all());
        $this->assertSame(2, Caravan::where('batch_id', $cows->id)->count());
    }

    public function test_a_breed_without_destination_goes_to_transit(): void
    {
        $angus = $this->ownBatch('Vaquillonas Angus');
        $cows = $this->ownBatch('Vacas de cría');

        $order = $this->apiAs('POST', '/entry-orders', [
            ...$this->heifersAndCows([$this->byBreed(1, 1, $angus->id), $this->destination(2, $cows->id)]),
            'estimated_weight' => 180,
            'confirm' => true,
        ])->assertCreated()->json('order');

        $this->assertTrue($order['needs_transit_batch']);
        $this->assertSame([['category_position' => 1, 'breed_position' => 2, 'sex' => 'H']], $order['uncovered']);
    }

    public function test_a_caravan_without_its_breed_goes_to_a_transit_batch_made_for_it(): void
    {
        $angus = $this->ownBatch('Vaquillonas Angus');
        $hereford = $this->ownBatch('Vaquillonas Hereford');
        $cows = $this->ownBatch('Vacas de cría');

        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->heifersAndCows([
                $this->byBreed(1, 1, $angus->id),
                $this->byBreed(1, 2, $hereford->id),
                $this->destination(2, $cows->id),
            ]),
            // A registration leaves nothing in transit: the other 4 head did not come off this truck.
            'dte' => $this->registerDte([$this->animal('EO-BN-1', 1, 1), $this->animal('EO-BN-2', 1, null)], [
                'head_count' => 6,
                'missing_head_count' => 4,
                'missing_reason' => 'Vienen en otro camión',
            ]),
        ])->assertCreated()->json('order');

        $this->assertNotNull($order['batch']);
        $this->assertSame($order['batch']['id'], Caravan::where('identification', 'EO-BN-2')->value('batch_id'));
        $this->assertSame($angus->id, Caravan::where('identification', 'EO-BN-1')->value('batch_id'));
    }

    public function test_a_breed_rule_is_of_a_breed_of_its_line_and_keeps_the_line_in_one_shape(): void
    {
        $own = $this->ownBatch('Vaquillonas');

        // Braford was declared for the cows, not for the heifers.
        $this->apiAs('POST', '/entry-orders', [...$this->heifersAndCows([$this->byBreed(1, 3, $own->id)]), 'confirm' => false])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_BREED_UNKNOWN');

        // Angus to one batch and "every breed" of the same line to another: one or the other.
        $this->apiAs('POST', '/entry-orders', [...$this->heifersAndCows([$this->byBreed(1, 1, $own->id), $this->destination(1, $own->id)]), 'confirm' => false])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DESTINATION_SCOPE_CONFLICT');
    }
}
