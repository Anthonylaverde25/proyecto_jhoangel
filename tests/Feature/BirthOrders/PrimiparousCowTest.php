<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Models\Caravan;
use App\Models\CaravanGestation;
use Database\Seeders\AnimalCategorySeeder;
use Illuminate\Support\Facades\DB;

/**
 * C part 2 (ciclo de cría): a primípara is a cow of her first calving, derived from her records:
 * her heifer-to-cow change by a calving (live, born dead, or an abortion declared as a calving)
 * and no calving after it. A cow bought as an adult is never one: her history is unknown here.
 */
class PrimiparousCowTest extends BirthOrderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!DB::table('animal_subcategories')->where('code', 'RODEO_GENERAL')->exists()) {
            $this->seed(AnimalCategorySeeder::class);
        }
    }

    public function test_a_heifer_after_her_first_live_calving_is_primiparous(): void
    {
        $heifer = $this->pregnantFemale('PRI-01');

        $this->calve($heifer, 'LIVE', now()->toDateString());

        $this->assertTrue($this->isPrimiparous('PRI-01'));
    }

    public function test_a_heifer_whose_first_calf_was_born_dead_is_primiparous(): void
    {
        $heifer = $this->pregnantFemale('PRI-02');

        $this->calve($heifer, 'STILLBORN', now()->toDateString());

        $this->assertTrue($this->isPrimiparous('PRI-02'));
    }

    public function test_an_abortion_declared_as_a_calving_makes_her_primiparous(): void
    {
        $heifer = $this->pregnantFemale('PRI-03');

        $this->apiAs('POST', "/caravans/{$heifer->id}/abortion", [
            'aborted_on' => now()->subDays(3)->toDateString(),
            'becomes_cow' => true,
        ])->assertStatus(200);

        $this->assertTrue($this->isPrimiparous('PRI-03'));
    }

    public function test_an_abortion_left_as_heifer_is_not(): void
    {
        $heifer = $this->pregnantFemale('PRI-04');

        $this->apiAs('POST', "/caravans/{$heifer->id}/abortion", [
            'aborted_on' => now()->subDays(3)->toDateString(),
            'becomes_cow' => false,
        ])->assertStatus(200);

        $this->assertFalse($this->isPrimiparous('PRI-04'));
    }

    public function test_her_second_calving_ends_it(): void
    {
        $heifer = $this->pregnantFemale('PRI-05');
        // Her first pregnancy, a year back.
        CaravanGestation::where('caravan_id', $heifer->id)->update([
            'start_date' => now()->subYear()->subDays(280)->toDateString(),
            'estimated_due_date' => now()->subYear()->toDateString(),
        ]);
        $this->calve($heifer, 'LIVE', now()->subYear()->toDateString());
        $this->assertTrue($this->isPrimiparous('PRI-05'));

        $this->pregnantAgain($heifer);
        $this->calve($heifer, 'LIVE', now()->toDateString());

        $this->assertFalse($this->isPrimiparous('PRI-05'));
    }

    public function test_a_cow_bought_as_an_adult_is_never_primiparous(): void
    {
        $cow = $this->pregnantFemale('PRI-06', category: 'VACA');

        $this->calve($cow, 'LIVE', now()->toDateString());

        $this->assertFalse($this->isPrimiparous('PRI-06'));
    }

    private function calve(Caravan $mother, string $outcome, string $date): void
    {
        $row = ['caravan_id' => $mother->id, 'outcome' => $outcome, 'birth_date' => $date];
        if ($outcome === 'LIVE') {
            $row['calf_sex'] = 'H';
        }

        $this->apiAs('POST', '/birth-orders/register', ['animals' => [$row]])->assertStatus(201);
    }

    private function pregnantAgain(Caravan $cow): void
    {
        CaravanGestation::create([
            'caravan_id' => $cow->id,
            'start_date' => now()->subDays(280)->toDateString(),
            'estimated_due_date' => now()->addDays(3)->toDateString(),
            'is_current' => true,
            'gestation_stage' => 'tail',
            'gestation_months' => 8.5,
        ]);
    }

    private function isPrimiparous(string $tag): bool
    {
        $row = collect($this->apiAs('GET', '/caravans/summary?search=' . $tag)->assertStatus(200)->json('data'))
            ->firstWhere('identification', $tag);
        $this->assertNotNull($row, "{$tag} is listed");

        return (bool) $row['is_primiparous'];
    }
}
