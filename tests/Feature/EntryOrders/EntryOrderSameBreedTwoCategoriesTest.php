<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use App\Models\Caravan;

/**
 * A purchase of several categories of one breed (6 Terneros and 4 Vaquillonas, all Angus Negro):
 * the same breed and coat is declared once per category, and an animal written in words takes the
 * breed line of its own category.
 */
class EntryOrderSameBreedTwoCategoriesTest extends EntryOrderTestCase
{
    /**
     * @param list<array<string, mixed>> $breeds
     * @return \Illuminate\Testing\TestResponse
     */
    private function calvesAndHeifers(array $breeds)
    {
        return $this->createOrder([
            'categories' => [
                ['category_id' => $this->categoryId('TERNERO'), 'head_count' => 6],
                ['category_id' => $this->categoryId('VAQUILLONA'), 'head_count' => 4],
            ],
            'sex_composition' => 'MIXED',
            'male_count' => 3,
            'female_count' => 7,
            'min_weight' => null,
            'max_weight' => null,
            'breeds' => $breeds,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function angusNegroForBoth(): array
    {
        $angus = ['breed_id' => $this->breedId('Angus'), 'color_id' => $this->colorId('Negro')];

        return [[...$angus, 'category_position' => 1], [...$angus, 'category_position' => 2]];
    }

    public function test_a_purchase_declares_the_same_breed_and_coat_for_two_categories(): void
    {
        $order = $this->calvesAndHeifers($this->angusNegroForBoth())->assertCreated()->json('order');

        $this->assertSame([1, 2], array_column($order['breeds'], 'category_position'));
        $this->assertSame(['AWAITING_DTE'], [$order['status']]);
    }

    public function test_the_same_breed_and_coat_twice_in_one_category_is_still_refused(): void
    {
        $angus = ['breed_id' => $this->breedId('Angus'), 'color_id' => $this->colorId('Negro'), 'category_position' => 1];

        $this->calvesAndHeifers([$angus, $angus])->assertUnprocessable()->assertJsonPath('code', 'BREED_DUPLICATED');
    }

    public function test_a_line_written_in_words_takes_the_breed_line_of_its_category(): void
    {
        $order = $this->calvesAndHeifers($this->angusNegroForBoth())->assertCreated()->json('order');
        $loaded = $this->loadDte($order['id'], 3, ['dte_number' => 'DTE-SB']);
        $sheetId = $this->apiAs('POST', "/entry-orders/{$order['id']}/receipt-sheets", ['dte_id' => $loaded['dtes'][0]['id']])
            ->json('order.receipt_sheets.0.id');

        $animals = $this->receive($order['id'], ['method' => 'SHEET', 'receipt_sheet_id' => $sheetId, 'animals' => [
            ['caravana' => 'EO-SB-1', 'sex' => 'M', 'breed_text' => 'Angus', 'color_text' => 'Negro', 'category_text' => 'Ternero'],
            ['caravana' => 'EO-SB-2', 'sex' => 'H', 'breed_text' => 'Angus', 'color_text' => 'Negro', 'category_text' => 'Vaquillona'],
        ]])->assertOk()->json('order.dtes.0.animals');

        $this->assertSame([1, 2], array_column($animals, 'breed_position'));
        $this->assertSame([1, 2], array_column($animals, 'category_position'));
        $this->assertSame($this->colorId('Negro'), Caravan::where('identification', 'EO-SB-2')->value('color_id'));
        $this->assertSame([], $this->apiAs('GET', "/entry-orders/{$order['id']}")->json('incidents'));
    }
}
