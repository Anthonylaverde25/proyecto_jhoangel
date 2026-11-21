<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

/**
 * More animals of a category, or of a breed the purchase counted, than were bought: they are
 * received as they came and an incident is left to settle with the seller, the way more of a sex
 * is. Head received without caravan count once their caravans are written.
 */
class EntryOrderLineExcessTest extends EntryOrderTestCase
{
    /**
     * Four heifers (two Angus, two Hereford) and four cows, all females: the sexes never tell a
     * heifer from a cow, only the category lines do.
     *
     * @return array<string, mixed>
     */
    private function heifersAndCows(): array
    {
        return $this->troop([
            'categories' => [
                ['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 4],
                ['category_id' => $this->categoryId('VACA'), 'head_count' => 4],
            ],
            'sex_composition' => 'FEMALE',
            'male_count' => null,
            'female_count' => null,
            'breeds' => [
                ['breed_id' => $this->breedId('Angus'), 'color_id' => $this->colorId('Negro'), 'category_position' => 1, 'head_count' => 2],
                ['breed_id' => $this->breedId('Hereford'), 'color_id' => $this->colorId('Pampa'), 'category_position' => 1, 'head_count' => 2],
                ['breed_id' => $this->breedId('Braford'), 'color_id' => $this->colorId('Colorado'), 'category_position' => 2],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function animal(string $tag, int $category, int $breed): array
    {
        return ['caravana' => $tag, 'sex' => null, 'category_position' => $category, 'breed_position' => $breed, 'weight' => null];
    }

    public function test_more_head_of_a_category_and_of_a_breed_raise_incidents(): void
    {
        // Five heifers (three Hereford) and three cows: eight head, as many as bought.
        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->heifersAndCows(),
            'dte' => $this->registerDte([
                $this->animal('EO-LX-1', 1, 1),
                $this->animal('EO-LX-2', 1, 1),
                $this->animal('EO-LX-3', 1, 2),
                $this->animal('EO-LX-4', 1, 2),
                $this->animal('EO-LX-5', 1, 2),
                $this->animal('EO-LX-6', 2, 3),
                $this->animal('EO-LX-7', 2, 3),
                $this->animal('EO-LX-8', 2, 3),
            ]),
        ])->assertCreated()->json('order');

        $incidents = collect($order['incidents'])->keyBy('type');
        $this->assertEqualsCanonicalizing(['EXCESS_CATEGORY', 'EXCESS_BREED'], $incidents->keys()->all());

        $this->assertSame('Categoría de más', $incidents['EXCESS_CATEGORY']['type_label']);
        $this->assertSame(['category_position' => 1, 'declared' => 4, 'received' => 5, 'excess' => 1], $incidents['EXCESS_CATEGORY']['metadata']);
        $this->assertStringStartsWith('Se compraron 4 Vaquillona;', $incidents['EXCESS_CATEGORY']['detail']);

        $this->assertSame(['breed_position' => 2, 'declared' => 2, 'received' => 3, 'excess' => 1], $incidents['EXCESS_BREED']['metadata']);
        $this->assertStringStartsWith('Se compraron 2 Hereford Pampa (Vaquillona);', $incidents['EXCESS_BREED']['detail']);

        $this->assertSame([['position' => 1, 'received_count' => 2], ['position' => 2, 'received_count' => 3]], $order['received_by_breed']);
    }

    public function test_only_what_a_reception_adds_over_the_purchase_is_raised(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->heifersAndCows(), 'confirm' => true])->assertCreated()->json('order');
        $dte = $this->loadDte($order['id'], 8)['dtes'][0];

        // Four heifers: as bought, nothing to raise.
        $this->receive($order['id'], [
            'dte_id' => $dte['id'],
            'animals' => [$this->animal('EO-LY-1', 1, 1), $this->animal('EO-LY-2', 1, 1), $this->animal('EO-LY-3', 1, 2), $this->animal('EO-LY-4', 1, 2)],
            'missing_head_count' => 0,
        ])->assertOk();

        // One more heifer: +1 of the category and +1 of Hereford, once.
        $after = $this->receive($order['id'], [
            'dte_id' => $dte['id'],
            'animals' => [$this->animal('EO-LY-5', 1, 2)],
            'missing_head_count' => 0,
        ])->assertOk()->json('order');

        $types = array_column($after['incidents'], 'type');
        sort($types);
        $this->assertSame(['EXCESS_BREED', 'EXCESS_CATEGORY'], $types);
        $this->assertSame(1, collect($after['incidents'])->firstWhere('type', 'EXCESS_CATEGORY')['metadata']['excess']);
    }

    public function test_a_single_category_raises_no_category_excess(): void
    {
        // One line only: more head than bought is the DTE's business, not a category's.
        $order = $this->apiAs('POST', '/entry-orders/register', [
            ...$this->troop(['head_count' => 2, 'sex_composition' => 'MALE', 'male_count' => null, 'female_count' => null]),
            'dte' => $this->registerDte($this->animals('LZ', 3)),
        ])->assertCreated()->json('order');

        $this->assertNotContains('EXCESS_CATEGORY', array_column($order['incidents'], 'type'));
    }
}
