<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

/**
 * Calves of several breeds may say how many males and females of each breed: "10 terneros:
 * 5 Angus (2 machos y 3 hembras) y 5 Brangus (hembras)". Optional, both counts or neither, only
 * for a category of both sexes; the troop's totals follow from them.
 */
class EntryOrderBreedSexTest extends EntryOrderTestCase
{
    /**
     * Ten calves, 5 Angus and 5 Brangus, with the males and females of each breed.
     *
     * @param array{0: ?int, 1: ?int} $angus   males and females of the Angus
     * @param array{0: ?int, 1: ?int} $brangus males and females of the Brangus
     * @param array<string, mixed>    $overrides
     *
     * @return array<string, mixed>
     */
    private function tenCalves(array $angus, array $brangus, array $overrides = []): array
    {
        return $this->troop([
            'categories' => [['category_id' => $this->categoryId('TERNERO'), 'head_count' => 10]],
            'sex_composition' => 'MIXED',
            'male_count' => null,
            'female_count' => null,
            'breeds' => [
                ['breed_id' => $this->breedId('Angus'), 'color_id' => null, 'category_position' => 1, 'head_count' => 5, 'male_count' => $angus[0], 'female_count' => $angus[1]],
                ['breed_id' => $this->breedId('Brangus'), 'color_id' => null, 'category_position' => 1, 'head_count' => 5, 'male_count' => $brangus[0], 'female_count' => $brangus[1]],
            ],
            ...$overrides,
        ]);
    }

    public function test_the_males_and_females_of_each_breed_are_kept_and_make_the_troop_totals(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([2, 3], [0, 5]), 'confirm' => true])
            ->assertCreated()
            ->json('order');

        $this->assertSame([[2, 3], [0, 5]], array_map(fn (array $b) => [$b['male_count'], $b['female_count']], $order['breeds']));
        $this->assertSame([2, 8], [$order['male_count'], $order['female_count']]);
    }

    public function test_totals_sent_with_the_breeds_must_agree(): void
    {
        $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([2, 3], [0, 5], ['male_count' => 2, 'female_count' => 8]), 'confirm' => true])
            ->assertCreated();

        $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([2, 3], [0, 5], ['male_count' => 5, 'female_count' => 5]), 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'SEX_COUNTS_CONTRADICT_BREEDS');
    }

    public function test_the_split_of_a_breed_is_complete_and_adds_up(): void
    {
        $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([2, null], [0, 5]), 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'BREED_SEX_COUNTS_MISSING');
        $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([2, 2], [0, 5]), 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'BREED_SEX_COUNTS_MISMATCH');
        $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([2, 3], [null, null]), 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'BREED_SEX_INCOMPLETE');
    }

    public function test_without_the_split_the_calves_stay_as_today(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([null, null], [null, null]), 'confirm' => true])
            ->assertCreated()
            ->json('order');

        $this->assertSame([null, null], [$order['male_count'], $order['female_count']]);
        $this->assertSame([null, null], array_column($order['breeds'], 'male_count'));
    }

    public function test_only_a_category_of_both_sexes_splits_its_breeds(): void
    {
        $heifers = $this->troop([
            'categories' => [['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 5]],
            'sex_composition' => 'FEMALE',
            'male_count' => null,
            'female_count' => null,
            'breeds' => [
                ['breed_id' => $this->breedId('Angus'), 'color_id' => null, 'category_position' => 1, 'head_count' => 5, 'male_count' => 0, 'female_count' => 5],
            ],
        ]);

        $this->apiAs('POST', '/entry-orders', [...$heifers, 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'BREED_SEX_NOT_EXPECTED');
    }

    public function test_more_of_a_sex_of_a_breed_than_bought_is_an_incident(): void
    {
        $order = $this->apiAs('POST', '/entry-orders', [...$this->tenCalves([2, 3], [0, 5]), 'confirm' => true])
            ->assertCreated()
            ->json('order');
        $order = $this->loadDte($order['id'], 10);

        // Three Angus males: one more than bought.
        $after = $this->receiveOn($order, [
            ...$this->animals('BS-AM', 3, 'M', 1),
            ...$this->animals('BS-AH', 2, 'H', 1),
        ]);

        $excess = collect($after['incidents'])->where('type', 'EXCESS_BREED')->pluck('detail')->all();
        $this->assertCount(1, $excess);
        $this->assertStringContainsString('Angus machos (Ternero)', $excess[0]);
        $this->assertStringContainsString('(+1)', $excess[0]);
    }
}
