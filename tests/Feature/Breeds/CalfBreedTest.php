<?php

declare(strict_types=1);

namespace Tests\Feature\Breeds;

use App\Models\Breed;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\BirthOrders\BirthOrderTestCase;

/**
 * The breed of a calf by composition (analisis_raza_de_la_cria, plan v2.1): half the sire's, half
 * the dam's; a breed that reaches the company's threshold, otherwise Cruza.
 */
class CalfBreedTest extends BirthOrderTestCase
{
    private int $angus;
    private int $hereford;
    private int $cruza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->angus = (int) Breed::firstOrCreate(['name' => 'Angus'])->id;
        $this->hereford = (int) Breed::firstOrCreate(['name' => 'Hereford'])->id;
        $this->cruza = (int) Breed::firstOrCreate(['name' => 'Cruza'])->id;
        Breed::whereKey($this->cruza)->update(['is_crossbred' => true]);
    }

    public function test_a_calf_born_without_breed_gets_the_proposal(): void
    {
        $bull = $this->bullOf('CB-T1', $this->angus);
        $cow = $this->cowOf('CB-V1', $this->angus, [$bull]);

        $calf = $this->born($cow, 'CB-C1');

        $this->assertSame([$this->angus, 'calculated'], [(int) $calf->breed_id, $calf->breed_source]);
        $this->assertSame([], $this->shares($calf));
    }

    public function test_hereford_by_angus_is_cruza_with_its_shares(): void
    {
        $cow = $this->cowOf('CB-V2', $this->hereford, [$this->bullOf('CB-T2', $this->angus)]);

        $calf = $this->born($cow, 'CB-C2');

        $this->assertSame([$this->cruza, 'calculated'], [(int) $calf->breed_id, $calf->breed_source]);
        $this->assertSame([$this->angus => 32768, $this->hereford => 32768], $this->shares($calf));
    }

    public function test_the_breed_that_came_with_the_calving_decides_calculated_or_manual(): void
    {
        $bull = $this->bullOf('CB-T3', $this->angus);

        $same = $this->born($this->cowOf('CB-V3', $this->angus, [$bull]), 'CB-C3', $this->angus);
        $this->assertSame('calculated', $same->breed_source);

        $other = $this->born($this->cowOf('CB-V4', $this->angus, [$bull]), 'CB-C4', $this->hereford);
        $this->assertSame([$this->hereford, 'manual'], [(int) $other->breed_id, $other->breed_source]);
        // The real composition is kept: one share, 100 % Angus (I2).
        $this->assertSame([$this->angus => 65536], $this->shares($other));
    }

    public function test_absorption_reaches_angus_by_threshold_in_the_fourth_generation(): void
    {
        $bull = $this->bullOf('CB-T5', $this->angus);
        $dam = $this->cowOf('CB-V5', $this->hereford, [$bull]);

        foreach ([1 => $this->cruza, 2 => $this->cruza, 3 => $this->cruza, 4 => $this->angus] as $generation => $breed) {
            $calf = $this->born($dam, "CB-G{$generation}", sex: 'H');
            $this->assertSame($breed, (int) $calf->breed_id, "generation {$generation}");
            $dam = $this->pregnant($calf, [$bull]);
        }

        $this->assertSame([$this->angus => 61440, $this->hereford => 4096], $this->shares($calf));
        $this->apiAs('GET', "/caravans/{$calf->id}")
            ->assertOk()
            ->assertJsonPath('data.breed_composition.by_threshold', true)
            ->assertJsonPath('data.breed_composition.text', 'Angus · 93,75 % Angus · 6,25 % Hereford · pura por umbral de la empresa');
    }

    public function test_changing_the_threshold_leaves_what_is_registered_and_applies_to_the_next_calving(): void
    {
        $bull = $this->bullOf('CB-T6', $this->angus);
        $first = $this->born($this->cowOf('CB-V6', $this->cruza, [$bull]), 'CB-C6', sex: 'H');
        $second = $this->born($this->pregnant($first, [$bull]), 'CB-C6B', sex: 'H');
        $this->assertSame($this->cruza, (int) $second->breed_id); // 75 % Angus

        $this->apiAs('PUT', '/settings/breed-purity-threshold', ['share' => 57344])->assertOk()->assertJsonPath('share', 57344);
        $this->apiAs('PUT', '/settings/breed-purity-threshold', ['share' => 58000])->assertStatus(422);

        $this->assertSame($this->cruza, (int) $second->fresh()->breed_id);
        $third = $this->born($this->pregnant($second, [$bull]), 'CB-C6C'); // 87,5 %
        $this->assertSame($this->angus, (int) $third->breed_id);
    }

    public function test_bulls_of_different_breed_wait_for_the_sire_and_confirming_completes_it(): void
    {
        $angusBull = $this->bullOf('CB-T7', $this->angus);
        $herefordBull = $this->bullOf('CB-T8', $this->hereford);
        $cow = $this->cowOf('CB-V7', $this->angus, [$angusBull, $herefordBull]);

        $proposal = $this->apiAs('POST', '/births/breed-proposals', ['rows' => [['mother_id' => $cow->id]]])->assertOk();
        $proposal->assertJsonPath('data.0.reason', 'SIRE_PENDING')->assertJsonPath('data.0.breed_id', null);

        $calf = $this->born($cow, 'CB-C7');
        $this->assertNull($calf->breed_id);

        $this->apiAs('POST', '/paternity/confirmations', [
            'confirmations' => [['calf_id' => $calf->id, 'father_id' => $angusBull->id, 'method' => 'phenotype']],
        ])->assertOk();

        $this->assertSame([$this->angus, 'calculated'], [(int) $calf->fresh()->breed_id, $calf->fresh()->breed_source]);
    }

    public function test_a_hand_chosen_breed_keeps_its_composition_and_its_calf_reaches_the_threshold(): void
    {
        $bull = $this->bullOf('CB-T9', $this->angus);
        $g1 = $this->born($this->cowOf('CB-V9', $this->hereford, [$bull]), 'CB-H1', sex: 'H');
        $g2 = $this->born($this->pregnant($g1, [$bull]), 'CB-H2', sex: 'H');
        $g3 = $this->born($this->pregnant($g2, [$bull]), 'CB-H3', sex: 'H'); // 87,5 % Angus, Cruza

        $this->edit($g3, $this->angus);
        $this->assertSame([$this->angus, 'manual'], [(int) $g3->fresh()->breed_id, $g3->fresh()->breed_source]);
        $this->assertSame([$this->angus => 57344, $this->hereford => 8192], $this->shares($g3));

        $g4 = $this->born($this->pregnant($g3->fresh(), [$bull]), 'CB-H4');
        $this->assertSame([$this->angus, 'calculated'], [(int) $g4->breed_id, $g4->breed_source]);

        // Back to the proposal: Cruza again, calculated.
        $this->apiAs('POST', "/caravans/{$g3->id}/breed/proposal")->assertOk()->assertJsonPath('data.breed_source', 'calculated');
        $this->assertSame($this->cruza, (int) $g3->fresh()->breed_id);
    }

    public function test_correcting_a_bought_cow_recalculates_her_descendants(): void
    {
        $bull = $this->bullOf('CB-T10', $this->angus);
        $cow = $this->cowOf('CB-V10', $this->hereford, [$bull]);
        $calf = $this->born($cow, 'CB-C10');
        $this->assertSame($this->cruza, (int) $calf->breed_id);

        $this->edit($cow->fresh(), $this->angus);

        $this->assertSame('declared', $cow->fresh()->breed_source);
        $this->assertSame([], $this->shares($cow));
        $this->assertSame($this->angus, (int) $calf->fresh()->breed_id);
        $this->assertSame([], $this->shares($calf));
    }

    public function test_correcting_an_outside_semen_recalculates_its_calves_and_the_pending_ones(): void
    {
        $semenId = (int) $this->apiAs('POST', '/semen/sires', ['name' => 'Don Ramón', 'breed_id' => $this->hereford])->assertStatus(201)->json('id');
        $otherBull = $this->bullOf('CB-T11', $this->angus);

        // Confirmed: the calf of Don Ramón.
        $confirmed = $this->born($this->cowOf('CB-V11', $this->angus, []), 'CB-C11');
        $this->apiAs('POST', '/paternity/confirmations', [
            'confirmations' => [['calf_id' => $confirmed->id, 'semen_sire_id' => $semenId, 'method' => 'operational']],
        ])->assertOk();
        $this->assertSame($this->cruza, (int) $confirmed->fresh()->breed_id);

        // Pending: Don Ramón or an Angus bull.
        $pendingCow = $this->cowOf('CB-V12', $this->angus, [$otherBull]);
        DB::table('gestation_sires')->insert([
            'gestation_id' => CaravanGestation::where('caravan_id', $pendingCow->id)->where('is_current', true)->value('id'),
            'sire_id' => null, 'semen_sire_id' => $semenId, 'is_confirmed' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $pending = $this->born($pendingCow, 'CB-C12');
        $this->assertNull($pending->breed_id);

        $this->apiAs('PATCH', "/semen/sires/{$semenId}", ['name' => 'Don Ramón', 'breed_id' => $this->angus])->assertOk();

        $this->assertSame($this->angus, (int) $confirmed->fresh()->breed_id);
        $this->assertSame([], $this->shares($confirmed));
        $this->assertSame($this->angus, (int) $pending->fresh()->breed_id);
    }

    public function test_proposals_of_another_company_are_not_found(): void
    {
        $other = Company::where('id', '!=', $this->company->id)->first() ?? Company::create(['name' => 'Campo Vecino Raza']);
        $foreign = Caravan::withoutGlobalScopes()->create(['company_id' => $other->id, 'identification' => 'CB-X1', 'sex' => 'H']);

        $this->apiAs('POST', '/births/breed-proposals', ['rows' => [['mother_id' => $foreign->id]]])->assertStatus(404);
    }

    public function test_the_recalculation_command_is_idempotent_and_keeps_hand_choices(): void
    {
        $bull = $this->bullOf('CB-T13', $this->angus);
        $manual = $this->born($this->cowOf('CB-V13', $this->hereford, [$bull]), 'CB-C13', $this->hereford);

        $this->artisan('caravans:recalculate-breed-compositions', ['--company' => $this->company->id])->assertSuccessful();
        $this->artisan('caravans:recalculate-breed-compositions', ['--company' => $this->company->id])->assertSuccessful();

        $this->assertSame([$this->hereford, 'manual'], [(int) $manual->fresh()->breed_id, $manual->fresh()->breed_source]);
        $this->assertSame([$this->angus => 32768, $this->hereford => 32768], $this->shares($manual));
    }

    public function test_a_dictated_calving_without_breed_tells_the_proposal_before_the_yes(): void
    {
        $angusBull = $this->bullOf('CB-T20', $this->angus);
        $herefordBull = $this->bullOf('CB-T21', $this->hereford);
        $this->cowOf('CB-V20', $this->hereford, [$angusBull]);
        $this->cowOf('CB-V21', $this->angus, [$angusBull, $herefordBull]);
        $this->cowOf('CB-V22', $this->angus, [$angusBull]);

        $response = $this->apiAs('POST', '/birth-orders/ai-births', ['dry_run' => true, 'births' => [
            ['caravan' => 'CB-V20', 'outcome' => 'LIVE', 'calf_sex' => 'H', 'calf_weight' => 30],
            ['caravan' => 'CB-V21', 'outcome' => 'LIVE', 'calf_sex' => 'M', 'calf_weight' => 31],
            ['caravan' => 'CB-V22', 'outcome' => 'LIVE', 'calf_sex' => 'M', 'calf_weight' => 32, 'calf_breed' => 'Hereford'],
        ]])->assertOk();

        $byMother = collect($response->json('data.results'))->keyBy('identification');
        $this->assertStringStartsWith('Cruza', (string) $byMother['CB-V20']['calf_breed_proposal']);
        $this->assertStringContainsString('50 % Angus', (string) $byMother['CB-V20']['calf_breed_proposal']);
        // Two bulls of different breed: no proposal until the sire is confirmed, and the reason says so.
        $this->assertStringStartsWith('Sin raza:', (string) $byMother['CB-V21']['calf_breed_proposal']);
        // A dictated breed wins: nothing to propose.
        $this->assertNull($byMother['CB-V22']['calf_breed_proposal']);
        $codes = collect($response->json('data.warnings'))->pluck('code')->all();
        $this->assertContains('CALF_BREED_MISSING', $codes);
        $this->assertNotContains('CALF_BREED_PROPOSED', $codes);
    }

    private function bullOf(string $tag, int $breedId): Caravan
    {
        $bull = $this->bull($tag);
        $bull->update(['breed_id' => $breedId]);

        return $bull->fresh();
    }

    /** @param Caravan[] $sires */
    private function cowOf(string $tag, int $breedId, array $sires): Caravan
    {
        $cow = $this->pregnantFemale($tag, sires: $sires, category: 'VACA');
        $cow->update(['breed_id' => $breedId]);

        return $cow->fresh();
    }

    /** A female born here, pregnant now by these bulls. @param Caravan[] $sires */
    private function pregnant(Caravan $female, array $sires): Caravan
    {
        $female->update(['sex' => 'H', 'category_id' => $this->categoryId('VACA')]);
        $gestation = CaravanGestation::create([
            'caravan_id' => $female->id,
            'start_date' => now()->subDays(280)->toDateString(),
            'estimated_due_date' => now()->addDays(3)->toDateString(),
            'is_current' => true,
        ]);
        foreach ($sires as $sire) {
            DB::table('gestation_sires')->insert(['gestation_id' => $gestation->id, 'sire_id' => $sire->id, 'is_confirmed' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $female->fresh();
    }

    private function born(Caravan $mother, string $calfTag, ?int $breedId = null, string $sex = 'M'): Caravan
    {
        $this->apiAs('POST', '/birth-orders/register', [
            'animals' => [[
                'caravan_id' => $mother->id, 'outcome' => 'LIVE', 'calf_identification' => $calfTag, 'calf_sex' => $sex,
                'calf_weight' => 30, 'birth_date' => now()->toDateString(), 'calf_breed_id' => $breedId,
            ]],
        ])->assertStatus(201);

        return Caravan::where('identification', $calfTag)->firstOrFail();
    }

    private function edit(Caravan $animal, int $breedId): void
    {
        $this->apiAs('POST', '/caravans', [
            'identification' => $animal->identification,
            'sex' => $animal->sex,
            'teeth' => (int) $animal->teeth,
            'breed_id' => $breedId,
            'batch_id' => $animal->batch_id,
        ])->assertSuccessful();
    }

    /** @return array<int, int> */
    private function shares(Caravan $animal): array
    {
        return DB::table('caravan_breed_shares')->where('caravan_id', $animal->id)->orderBy('breed_id')
            ->pluck('share', 'breed_id')->map(fn ($share): int => (int) $share)->all();
    }
}
