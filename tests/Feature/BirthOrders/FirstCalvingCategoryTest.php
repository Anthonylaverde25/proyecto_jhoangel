<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\Caravan;
use Database\Seeders\AnimalCategorySeeder;
use Illuminate\Support\Facades\DB;

/**
 * C (ciclo de cría): a heifer that calves becomes Vaca · Rodeo General, with the event in her
 * category history, whatever happened to the calf: live (V), born dead (NM) or died at foot (M).
 * A cow keeps her category and subcategory. An abortion is decided where it is registered.
 */
class FirstCalvingCategoryTest extends BirthOrderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->subcategoryId('VACA', 'RODEO_GENERAL') === 0) {
            $this->seed(AnimalCategorySeeder::class);
        }
    }

    public function test_a_heifer_with_a_live_calf_becomes_a_rodeo_general_cow_with_the_event(): void
    {
        $heifer = $this->replacementHeifer('FC-V1');

        $this->register($heifer, ['outcome' => 'LIVE', 'calf_sex' => 'H']);

        $this->assertCowOfRodeoGeneral($heifer);
        $this->assertPromotionEvent($heifer, 'CALVING');
    }

    public function test_a_heifer_whose_calf_died_at_foot_is_promoted_the_same_way(): void
    {
        $heifer = $this->replacementHeifer('FC-M1');

        $this->register($heifer, ['outcome' => 'PERINATAL_DEATH', 'calf_sex' => 'M']);

        $this->assertCowOfRodeoGeneral($heifer);
        $this->assertPromotionEvent($heifer, 'CALVING');
    }

    public function test_a_heifer_whose_calf_was_born_dead_is_promoted_as_before(): void
    {
        $heifer = $this->replacementHeifer('FC-NM1');

        $this->register($heifer, ['outcome' => 'STILLBORN']);

        $this->assertCowOfRodeoGeneral($heifer);
        $this->assertPromotionEvent($heifer, 'STILLBIRTH');
    }

    public function test_a_plantel_cow_keeps_her_subcategory_after_any_calving(): void
    {
        $live = $this->plantelCow('FC-P1');
        $dead = $this->plantelCow('FC-P2');

        $this->register($live, ['outcome' => 'LIVE', 'calf_sex' => 'H']);
        $this->register($dead, ['outcome' => 'STILLBORN']);

        foreach ([$live, $dead] as $cow) {
            $this->assertSame($this->subcategoryId('VACA', 'PLANTEL'), (int) $cow->fresh()->subcategory_id);
            $this->assertSame(0, DB::table('caravan_category_changes')->where('caravan_id', $cow->id)->count());
        }
    }

    /** @param array<string, mixed> $row */
    private function register(Caravan $mother, array $row): void
    {
        $this->apiAs('POST', '/birth-orders/register', [
            'animals' => [['caravan_id' => $mother->id, 'birth_date' => now()->toDateString(), ...$row]],
        ])->assertStatus(201);
    }

    private function replacementHeifer(string $tag): Caravan
    {
        $heifer = $this->pregnantFemale($tag);
        $heifer->update(['subcategory_id' => $this->subcategoryId('VAQUILLONA', 'REPOSICION')]);

        return $heifer;
    }

    private function plantelCow(string $tag): Caravan
    {
        $cow = $this->pregnantFemale($tag, category: 'VACA');
        $cow->update(['subcategory_id' => $this->subcategoryId('VACA', 'PLANTEL')]);

        return $cow;
    }

    private function assertCowOfRodeoGeneral(Caravan $female): void
    {
        $fresh = $female->fresh();
        $this->assertSame($this->categoryId('VACA'), (int) $fresh->category_id);
        $this->assertSame($this->subcategoryId('VACA', 'RODEO_GENERAL'), (int) $fresh->subcategory_id);
    }

    private function assertPromotionEvent(Caravan $female, string $cause): void
    {
        $events = DB::table('caravan_category_changes')->where('caravan_id', $female->id)->get();

        $this->assertCount(1, $events);
        $this->assertSame($cause, $events[0]->cause);
        $this->assertSame($this->categoryId('VAQUILLONA'), (int) $events[0]->from_category_id);
        $this->assertSame($this->subcategoryId('VAQUILLONA', 'REPOSICION'), (int) $events[0]->from_subcategory_id);
        $this->assertSame($this->categoryId('VACA'), (int) $events[0]->to_category_id);
        $this->assertSame('GESTATION', $events[0]->source_type);
    }

    private function subcategoryId(string $category, string $code): int
    {
        return (int) DB::table('animal_subcategories as s')
            ->join('animal_categories as c', 'c.id', '=', 's.category_id')
            ->where('c.code', $category)
            ->where('s.code', $code)
            ->value('s.id');
    }
}
