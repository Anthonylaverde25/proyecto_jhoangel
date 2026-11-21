<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Caravan;

/**
 * A breed of the purchase may belong to one category line: "2 heifers Angus Negro and 2 cows
 * Hereford Pampa". A caravan of that line takes the line's breed without being asked, and one of
 * another line that comes with it is received as it is and reported to the seller.
 */
class EntryOrderBreedByCategoryTest extends EntryOrderTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function heifersAndCows(): array
    {
        return $this->troop([
            'categories' => [
                ['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 2],
                ['category_id' => $this->categoryId('VACA'), 'head_count' => 2],
            ],
            'sex_composition' => 'FEMALE',
            'male_count' => null,
            'female_count' => null,
            'breeds' => [
                ['breed_id' => $this->breedId('Angus'), 'color_id' => $this->colorId('Negro'), 'category_position' => 1],
                ['breed_id' => $this->breedId('Hereford'), 'color_id' => $this->colorId('Pampa'), 'category_position' => 2],
            ],
        ]);
    }

    public function test_each_breed_says_its_category(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->heifersAndCows(), 'confirm' => true])->assertCreated()->json('order');

        $this->assertSame([1, 2], array_column($order['breeds'], 'category_position'));
    }

    public function test_a_breed_for_a_category_the_order_does_not_declare_is_refused(): void
    {
        $troop = $this->heifersAndCows();
        $troop['breeds'][1]['category_position'] = 3;

        $this->apiAs('POST', '/entry-orders', [...$troop, 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BREED_CATEGORY_UNKNOWN');
    }

    public function test_a_caravan_takes_the_breed_of_its_category_and_another_is_reported(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->heifersAndCows(), 'confirm' => true])->json('order');
        $loaded = $this->loadDte($order['id'], 3);

        $received = $this->receive($order['id'], [
            'dte_id' => $loaded['dtes'][0]['id'],
            'animals' => [
                // A heifer without breed: Angus Negro, the heifers' own.
                ['caravana' => 'EO-BC-1', 'category_position' => 1],
                // A cow written as Hereford: right.
                ['caravana' => 'EO-BC-2', 'category_position' => 2, 'breed_position' => 2],
                // A heifer written as Hereford, the cows' breed: received, and reported.
                ['caravana' => 'EO-BC-3', 'category_position' => 1, 'breed_position' => 2],
            ],
        ])->assertOk()->json();

        $this->assertSame($this->breedId('Angus'), (int) Caravan::where('identification', 'EO-BC-1')->value('breed_id'));
        $this->assertSame($this->breedId('Hereford'), (int) Caravan::where('identification', 'EO-BC-3')->value('breed_id'));
        $this->assertContains('BREED_NOT_OF_CATEGORY', array_column($received['warnings'], 'code'));

        $mismatch = array_values(array_filter($received['order']['incidents'], fn (array $i) => $i['type'] === 'BREED_MISMATCH'));
        $this->assertCount(1, $mismatch);
        $this->assertStringContainsString('EO-BC-3', $mismatch[0]['detail']);
        $this->assertStringContainsString('otra categoría', $mismatch[0]['detail']);
    }
}
