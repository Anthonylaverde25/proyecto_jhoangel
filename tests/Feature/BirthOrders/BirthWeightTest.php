<?php

declare(strict_types=1);

namespace Tests\Feature\BirthOrders;

use App\Core\Enums\WeighingSource;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Services\CaravanWeighingRecorder;
use App\Core\ValueObjects\WeighingReading;
use App\Models\Caravan;
use App\Models\CaravanWeight;
use App\Models\MilestoneWeighing;
use App\Models\MilestoneWeighingIncident;
use App\Models\WeighingType;

/**
 * A live calf is born with its weight or with "se pesa después". Without it, its birth weight stays
 * pending within the company's scale (birth: 1/2/3/5 days by default); past it, it is lost and a
 * novedad is raised. Weighing later by itself raises nothing.
 */
class BirthWeightTest extends BirthOrderTestCase
{
    public function test_a_live_calf_without_weight_and_without_the_declaration_is_refused(): void
    {
        $mother = $this->pregnantFemale('BW-M1');

        $this->scan(null, [[...$this->liveRow($mother, 'BW-C1', weight: null), 'no_pesado' => false]])
            ->assertStatus(422)
            ->assertJsonPath('row_errors.0.errors.0.code', 'WEIGHT_MISSING');

        $this->apiAs('POST', '/birth-orders/register', [
            'not_weighed_rest' => false,
            'animals' => [['caravan_id' => $mother->id, 'outcome' => 'LIVE', 'calf_identification' => 'BW-C1', 'calf_sex' => 'M', 'birth_date' => now()->toDateString()]],
        ])->assertStatus(422)->assertJsonPath('row_errors.0.errors.0.code', 'WEIGHT_MISSING');
    }

    public function test_weighed_at_birth_closes_and_weighed_later_stays_pending(): void
    {
        $a = $this->pregnantFemale('BW-M2');
        $b = $this->pregnantFemale('BW-M3');

        $this->apiAs('POST', '/birth-orders/register', [
            'animals' => [
                ['caravan_id' => $a->id, 'outcome' => 'LIVE', 'calf_identification' => 'BW-C2', 'calf_sex' => 'M', 'calf_weight' => 33, 'birth_date' => now()->toDateString()],
                ['caravan_id' => $b->id, 'outcome' => 'LIVE', 'calf_identification' => 'BW-C3', 'calf_sex' => 'H', 'calf_not_weighed' => true, 'birth_date' => now()->subDay()->toDateString()],
            ],
        ])->assertStatus(201)->assertJsonPath('data.pending_weights', 1);

        $weighed = (int) Caravan::where('identification', 'BW-C2')->value('id');
        $this->assertSame('WEIGHED', MilestoneWeighing::where('caravan_id', $weighed)->value('status'));
        $this->assertSame(0, MilestoneWeighing::where('caravan_id', $weighed)->value('elapsed_days'));

        $pending = $this->apiAs('GET', '/milestone-weighings/pending?milestone=BIRTH')->assertOk();
        $this->assertSame(['BW-C3'], array_column($pending->json('calves'), 'identification'));
        $this->assertSame('ON_TIME', $pending->json('calves.0.stage'));
        $this->assertSame(1, $pending->json('counts.BIRTH.ON_TIME'));
        $this->assertSame(0, MilestoneWeighingIncident::count());

        // Before the weighing, the calf tells what it would count as.
        $this->apiAs('GET', '/caravans/'.$pending->json('calves.0.caravan_id').'/milestone-weighing')->assertOk()
            ->assertJsonPath('data.label', 'peso al nacer')
            ->assertJsonPath('data.counts_until', now()->subDay()->addDays(5)->toDateString())
            ->assertJsonPath('data.stage', 'ON_TIME');

        // Weighed two days after birth: the birth weight, late.
        $calf = (int) Caravan::where('identification', 'BW-C3')->value('id');
        $this->apiAs('POST', '/milestone-weighings/weights', [
            'weighing_date' => now()->addDay()->toDateString(),
            'weights' => [['caravan_id' => $calf, 'weight' => 35]],
        ])->assertStatus(422)->assertJsonPath('code', 'FUTURE_DATE');
        $this->apiAs('POST', '/milestone-weighings/weights', [
            'weighing_date' => now()->toDateString(),
            'weights' => [['caravan_id' => $calf, 'weight' => 35]],
        ])->assertOk();

        $this->assertSame(WeighingType::idOf(WeighingTypeCode::BIRTH), (int) CaravanWeight::where('caravan_id', $calf)->value('weighing_type_id'));
        $row = MilestoneWeighing::where('caravan_id', $calf)->first();
        $this->assertSame('WEIGHED', $row->status);
        $this->assertSame(1, $row->elapsed_days);
        $this->assertSame('ON_TIME', $row->stage);
    }

    public function test_a_scanned_sheet_declares_it_per_row_and_a_broken_scale_is_raised(): void
    {
        $mother = $this->pregnantFemale('BW-M4');
        $emitted = $this->emit([$mother])->assertStatus(201);

        $this->scan((int) $emitted->json('id'), [[...$this->liveRow($mother, 'BW-C4', weight: null), 'no_pesado' => true]], [
            'weighing_incident' => ['type' => 'NO_SCALE', 'detail' => 'La balanza quedó en el otro campo.'],
        ])->assertCreated()->assertJsonPath('data.pending_weights', 1);

        $incident = MilestoneWeighingIncident::firstOrFail();
        $this->assertSame('NO_SCALE', $incident->type);
        $this->assertSame('BIRTH', $incident->milestone);
        $this->assertStringContainsString('BW-C4', $incident->detail);
        $this->assertSame((int) $emitted->json('id'), (int) $incident->birth_order_id);
    }

    public function test_past_the_scale_the_birth_weight_is_lost(): void
    {
        $mother = $this->pregnantFemale('BW-M5', dueInDays: -5);

        $this->apiAs('POST', '/birth-orders/register', [
            'animals' => [['caravan_id' => $mother->id, 'outcome' => 'LIVE', 'calf_identification' => 'BW-C5', 'calf_sex' => 'M', 'birth_date' => now()->subDays(6)->toDateString()]],
        ])->assertStatus(201);

        $this->assertSame([], $this->apiAs('GET', '/milestone-weighings/pending')->json('calves'));
        $calf = (int) Caravan::where('identification', 'BW-C5')->value('id');
        $this->assertSame('EXPIRED', MilestoneWeighing::where('caravan_id', $calf)->value('status'));
        $this->assertSame('EXPIRED', MilestoneWeighingIncident::value('type'));

        app(CaravanWeighingRecorder::class)->record($calf, WeighingReading::typical(48, now(), WeighingTypeCode::CONTROL, WeighingSource::MANUAL));
        $this->assertSame(WeighingType::idOf(WeighingTypeCode::CONTROL), (int) CaravanWeight::where('caravan_id', $calf)->value('weighing_type_id'));
    }

    public function test_an_ai_birth_without_weight_asks_and_records_only_when_told(): void
    {
        $this->pregnantFemale('BW-M6');
        $births = [['caravan' => 'BW-M6', 'outcome' => 'LIVE', 'calf_sex' => 'H', 'calf_tag' => 'BW-C6']];

        $asked = $this->apiAs('POST', '/birth-orders/ai-births', ['dry_run' => true, 'not_weighed_rest' => false, 'births' => $births])->assertOk();
        $this->assertSame('WEIGHT_MISSING', $asked->json('data.problems.0.kind'));

        $done = $this->apiAs('POST', '/birth-orders/ai-births', ['not_weighed_rest' => true, 'births' => $births])->assertCreated();
        $this->assertTrue($done->json('data.results.0.not_weighed'));
        $this->assertSame('PENDING', MilestoneWeighing::where('caravan_id', Caravan::where('identification', 'BW-C6')->value('id'))->value('status'));
    }
}
