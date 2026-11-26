<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use Tests\Feature\DryRun\AssertsDryRun;
use App\Models\Batch;
use App\Models\BirthOrderAnimal;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\Color;
use Illuminate\Support\Facades\DB;

/**
 * What the PAR-01 processing checks on each row, and what it decides the system knows better than
 * the paper: where the calf is born and who its sire is.
 */
class Par01SheetTest extends BirthOrderTestCase
{
    use AssertsDryRun;

    public function test_the_calf_is_born_where_its_mother_is_now(): void
    {
        $a = $this->pregnantFemale('BO-G1');
        $orderId = (int) $this->emit([$a])->json('id');

        // The mother is moved to the calving paddock after the order was issued.
        $paddock = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Potrero Parición BO',
            'activity_id' => $this->activityId('CRIA'),
            'is_confined' => false,
            'is_active' => true,
        ]);
        $a->update(['batch_id' => $paddock->id]);

        $response = $this->scan($orderId, [$this->liveRow($a, 'BO-GC1')])->assertStatus(201);

        $this->assertSame($paddock->id, (int) Caravan::where('identification', 'BO-GC1')->value('batch_id'));
        $this->assertContains('MOTHER_MOVED', array_column($response->json('data.warnings'), 'code'));
    }

    public function test_a_dry_run_answers_as_the_real_sheet_and_saves_nothing(): void
    {
        $mother = $this->pregnantFemale('BO-DRY1');
        $orderId = (int) $this->emit([$mother])->json('id');
        $sheet = fn () => $this->scan($orderId, [$this->liveRow($mother, 'BO-DRYC1')]);

        $this->assertDryRunLeavesNothing(['caravans', 'caravan_movements', 'caravan_lineage', 'caravan_gestations'], $sheet, 201);
        $this->assertNull(Caravan::where('identification', 'BO-DRYC1')->first());

        $sheet()->assertStatus(201);
        $this->assertNotNull(Caravan::where('identification', 'BO-DRYC1')->first());
    }

    public function test_every_problem_is_reported_per_row_and_nothing_is_saved(): void
    {
        Caravan::create(['company_id' => $this->company->id, 'identification' => 'BO-TAKEN', 'sex' => 'M']);
        $a = $this->pregnantFemale('BO-H1');
        $b = $this->pregnantFemale('BO-H2');
        $c = $this->pregnantFemale('BO-H3');
        $d = $this->pregnantFemale('BO-H4');
        $orderId = (int) $this->emit([$a, $b, $c, $d])->json('id');

        $response = $this->scan($orderId, [
            // Calf data written but no outcome marked.
            ['caravana_madre' => $a->identification, 'caravana_cria' => 'BO-HC1', 'sexo' => 'M', 'fecha_nacimiento' => now()->toDateString()],
            // Tag already in use.
            $this->liveRow($b, 'BO-TAKEN'),
            // No date: never taken from the header.
            [...$this->liveRow($c, 'BO-HC3'), 'fecha_nacimiento' => null],
            // Future date and unknown sex.
            [...$this->liveRow($d, 'BO-HC4', 'X'), 'fecha_nacimiento' => now()->addDays(3)->toDateString()],
        ])->assertStatus(422);

        $codes = [];
        foreach ($response->json('row_errors') as $row) {
            foreach ($row['errors'] as $error) {
                $codes[] = $error['code'];
            }
        }

        $this->assertContains('OUTCOME_MISSING', $codes);
        $this->assertContains('CALF_TAG_IN_USE', $codes);
        $this->assertContains('DATE_MISSING', $codes);
        $this->assertContains('FUTURE_DATE', $codes);
        $this->assertContains('CALF_SEX_UNKNOWN', $codes);
        $this->assertSame(0, Caravan::where('identification', 'like', 'BO-HC%')->count());
        $this->assertSame(4, BirthOrderAnimal::where('birth_order_id', $orderId)->where('status', 'PENDING')->count());
    }

    public function test_an_unplanned_calving_joins_the_order(): void
    {
        $a = $this->pregnantFemale('BO-I1');
        $surprise = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->breedingB->id,
            'identification' => 'BO-I-SURPRISE',
            'sex' => 'H',
            'category_id' => $this->categoryId('VACA'),
        ]);
        $orderId = (int) $this->emit([$a])->json('id');

        // Without the "Fuera de orden" box the tag could just as well be a misreading: it is not
        // taken as a calving outside the plan.
        $this->scan($orderId, [
            ['caravana_madre' => $a->identification],
            $this->liveRow($surprise, 'BO-IC1', 'H'),
        ])->assertStatus(422)->assertJsonPath('row_errors.0.errors.0.code', 'OUTSIDE_ORDER_NOT_DECLARED');

        $response = $this->scan($orderId, [
            ['caravana_madre' => $a->identification],
            [...$this->liveRow($surprise, 'BO-IC1', 'H'), 'fuera_de_orden' => 'X'],
        ])->assertStatus(201);

        $this->assertSame(1, $response->json('data.unplanned_count'));

        $order = $this->apiAs('GET', "/birth-orders/{$orderId}")->assertOk();
        $this->assertSame('PARTIAL', $order->json('status'));
        $this->assertSame(1, $order->json('planned_head_count'));
        $this->assertSame(2, $order->json('head_count'));
        $this->assertSame($this->breedingB->id, (int) Caravan::where('identification', 'BO-IC1')->value('batch_id'));
    }

    public function test_a_row_already_resolved_with_something_else_is_a_warning(): void
    {
        $a = $this->pregnantFemale('BO-J1');
        $b = $this->pregnantFemale('BO-J2');
        $orderId = (int) $this->emit([$a, $b])->json('id');

        $this->scan($orderId, [$this->liveRow($a, 'BO-JC1')])->assertStatus(201);

        // Another calf tag for her: what is registered is kept, and the rest of the sheet goes on.
        $response = $this->scan($orderId, [$this->liveRow($a, 'BO-JC2'), $this->liveRow($b, 'BO-JC3')])->assertStatus(201);

        $this->assertContains('ALREADY_RESOLVED_DIFFERS', array_column($response->json('data.warnings'), 'code'));
        $this->assertSame(1, $response->json('data.differs_count'));
        $this->assertSame(0, Caravan::where('identification', 'BO-JC2')->count());
        $this->assertSame(1, Caravan::where('identification', 'BO-JC3')->count());
    }

    public function test_the_sire_is_resolved_by_the_gestation_when_left_empty(): void
    {
        $bull = $this->bull('BO-TORO-1');
        $bullB = $this->bull('BO-TORO-2');
        $confirmed = $this->pregnantFemale('BO-K1', sires: [$bull]);
        $single = $this->pregnantFemale('BO-K3', sires: [$bull]);
        $several = $this->pregnantFemale('BO-K2', sires: [$bull, $bullB]);
        // Confirmed at the chute (the order had a single bull all along).
        DB::table('gestation_sires')
            ->where('gestation_id', CaravanGestation::where('caravan_id', $confirmed->id)->value('id'))
            ->update(['is_confirmed' => true]);
        $orderId = (int) $this->emit([$confirmed, $single, $several])->json('id');

        // The resource suggests only a confirmed sire: an unconfirmed one, even alone, is not.
        $order = $this->apiAs('GET', "/birth-orders/{$orderId}")->assertOk();
        $suggested = array_column($order->json('animals'), 'suggested_sire_id', 'identification');
        $this->assertSame($bull->id, $suggested['BO-K1']);
        $this->assertNull($suggested['BO-K3']);
        $this->assertNull($suggested['BO-K2']);

        $this->scan($orderId, [
            $this->liveRow($confirmed, 'BO-KC1'),
            $this->liveRow($single, 'BO-KC3'),
            $this->liveRow($several, 'BO-KC2', 'H'),
        ])->assertStatus(201);

        $fatherOf = fn (string $tag) => CaravanLineage::where('caravan_id', Caravan::where('identification', $tag)->value('id'))->value('father_id');
        $this->assertSame($bull->id, (int) $fatherOf('BO-KC1'));
        // Without a confirmed sire it waits in "Paternidad pendiente", even with a single candidate.
        $this->assertNull($fatherOf('BO-KC3'));
        $this->assertNull($fatherOf('BO-KC2'));
    }

    public function test_the_coat_is_one_of_the_catalog_and_of_the_breed(): void
    {
        $a = $this->pregnantFemale('BO-P1');
        $b = $this->pregnantFemale('BO-P2');
        $c = $this->pregnantFemale('BO-P3');
        $orderId = (int) $this->emit([$a, $b, $c])->json('id');

        $response = $this->scan($orderId, [
            [...$this->liveRow($a, 'BO-PC1'), 'raza' => 'Angus', 'pelaje' => 'Pampa'],
            [...$this->liveRow($b, 'BO-PC2'), 'raza' => 'Angus', 'pelaje' => 'Verde'],
        ])->assertStatus(422);
        $this->assertSame(['COLOR_NOT_OF_BREED', 'COLOR_UNKNOWN'], array_map(fn ($r) => $r['errors'][0]['code'], $response->json('row_errors')));
        $this->assertSame('pelaje', $response->json('row_errors.0.errors.0.field'));

        // Read as written (accents and case aside), or chosen by id; without a breed, any coat.
        $this->scan($orderId, [
            [...$this->liveRow($a, 'BO-PC1'), 'raza' => 'angus', 'pelaje' => 'NEGRO'],
            [...$this->liveRow($b, 'BO-PC2'), 'pelaje' => 'Overo Colorado'],
            [...$this->liveRow($c, 'BO-PC3'), 'raza' => 'Hereford', 'color_id' => Color::where('name', 'Pampa')->value('id')],
        ])->assertStatus(201);

        $this->assertSame('Negro', Color::whereKey(Caravan::where('identification', 'BO-PC1')->value('color_id'))->value('name'));
        $this->assertSame('Overo Colorado', Color::whereKey(Caravan::where('identification', 'BO-PC2')->value('color_id'))->value('name'));
        $this->assertSame('Pampa', Color::whereKey(Caravan::where('identification', 'BO-PC3')->value('color_id'))->value('name'));
    }

        public function test_a_declared_sire_must_be_a_male(): void
    {
        $a = $this->pregnantFemale('BO-L1');
        $cow = $this->pregnantFemale('BO-L2');
        $orderId = (int) $this->emit([$a])->json('id');

        $this->scan($orderId, [[...$this->liveRow($a, 'BO-LC1'), 'father_id' => $cow->id]])
            ->assertStatus(422)
            ->assertJsonPath('row_errors.0.errors.0.code', 'FATHER_NOT_MALE');
    }

    public function test_atrasada_mark_is_accepted_as_overdue(): void
    {
        $a = $this->pregnantFemale('BO-ATR1', dueInDays: -3);
        $b = $this->pregnantFemale('BO-ATR2', dueInDays: -5);
        $orderId = (int) $this->emit([$a, $b])->json('id');

        $response = $this->scan($orderId, [
            ['caravana_madre' => $a->identification, 'resultado' => 'ATRASADA', 'fecha_nacimiento' => now()->toDateString()],
            [...$this->liveRow($b, 'BO-ATRC2'), 'resultado' => 'ATRASADA, V'],
        ])->assertStatus(201);

        $this->assertSame(1, $response->json('data.overdue_new_count'));
        $this->assertSame(1, $response->json('data.live_count'));
        $this->assertSame('OVERDUE', BirthOrderAnimal::where('birth_order_id', $orderId)->where('mother_caravan_id', $a->id)->value('status'));
        $this->assertSame('BORN', BirthOrderAnimal::where('birth_order_id', $orderId)->where('mother_caravan_id', $b->id)->value('status'));
    }
}
