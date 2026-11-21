<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

/**
 * A category line with several breeds may say how many head are of each: "5 heifers, 3 Angus and
 * 2 Hereford". It is optional; when said, the breeds add up to the line.
 */
class EntryOrderBreedHeadsTest extends EntryOrderTestCase
{
    /**
     * @param array<int, ?int> $heads head of each breed of the heifers' line
     *
     * @return array<string, mixed>
     */
    private function fiveHeifers(array $heads): array
    {
        return $this->troop([
            'categories' => [['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 5]],
            'sex_composition' => 'FEMALE',
            'male_count' => null,
            'female_count' => null,
            'breeds' => [
                ['breed_id' => $this->breedId('Angus'), 'color_id' => $this->colorId('Negro'), 'category_position' => 1, 'head_count' => $heads[0]],
                ['breed_id' => $this->breedId('Hereford'), 'color_id' => $this->colorId('Pampa'), 'category_position' => 1, 'head_count' => $heads[1]],
            ],
        ]);
    }

    public function test_the_head_of_each_breed_is_kept(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->fiveHeifers([3, 2]), 'confirm' => true])->assertCreated()->json('order');

        $this->assertSame([3, 2], array_column($order['breeds'], 'head_count'));
    }

    public function test_the_head_of_each_breed_is_optional(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->fiveHeifers([null, null]), 'confirm' => true])->assertCreated()->json('order');

        $this->assertSame([null, null], array_column($order['breeds'], 'head_count'));
    }

    public function test_breeds_that_do_not_add_up_to_the_line_are_refused(): void
    {
        $this->apiAs('POST', '/entry-orders', [...$this->fiveHeifers([3, 3]), 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'BREED_HEADS_EXCEEDED');
        $this->apiAs('POST', '/entry-orders', [...$this->fiveHeifers([3, 1]), 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'BREED_HEADS_MISMATCH');
        $this->apiAs('POST', '/entry-orders', [...$this->fiveHeifers([3, null]), 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'BREED_HEADS_INCOMPLETE');
    }

    public function test_a_draft_may_count_some_breeds_only(): void
    {
        $this->apiAs('POST', '/entry-orders', [...$this->fiveHeifers([3, null]), 'confirm' => false])->assertCreated();
    }
}
