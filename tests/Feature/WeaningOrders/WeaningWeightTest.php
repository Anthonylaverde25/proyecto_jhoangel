<?php

declare(strict_types=1);

namespace Tests\Feature\WeaningOrders;

use App\Core\Enums\WeighingSource;
use App\Core\Enums\WeighingTypeCode;
use App\Models\Caravan;
use App\Core\Services\CaravanWeighingRecorder;
use App\Core\ValueObjects\WeighingReading;
use App\Models\CaravanWeight;
use App\Models\MilestoneWeighing;
use App\Models\MilestoneWeighingIncident;
use App\Models\WeaningOrderAnimal;
use App\Models\WeighingType;

/**
 * The weaning weight is the key figure of a cow-calf operation: a calf is weaned with its weight or
 * with the declaration that it is weighed later, and then it stays pending within the company's
 * scale: weighed in time it is the weaning weight, with its days and stage; past it, it is lost.
 */
class WeaningWeightTest extends WeaningOrderTestCase
{
    public function test_a_calf_without_weight_and_without_the_declaration_is_refused(): void
    {
        $calf = $this->nursingCalf('WW-01', 'M');

        $this->register([$calf], ['not_weighed_rest' => false])
            ->assertStatus(422)
            ->assertJsonPath('row_errors.0.errors.0.code', 'WEIGHT_MISSING');
    }

    public function test_a_calf_declared_not_weighed_stays_pending_and_out_of_the_batch_average(): void
    {
        $weighed = $this->nursingCalf('WW-02', 'M');
        $notWeighed = $this->nursingCalf('WW-03', 'H');
        $this->birthWeight($notWeighed, 34);

        $this->register([$weighed, $notWeighed], [
            'not_weighed_rest' => false,
            'animals' => [
                ['caravan_id' => $weighed->id, 'destination_key' => 'd1', 'weight' => 180],
                ['caravan_id' => $notWeighed->id, 'destination_key' => 'd1', 'not_weighed' => true],
            ],
        ])->assertStatus(201);

        $this->assertTrue((bool) WeaningOrderAnimal::where('caravan_id', $notWeighed->id)->value('not_weighed'));
        // The birth weight stays in the history but stops being the current one.
        $this->assertFalse(CaravanWeight::where('caravan_id', $notWeighed->id)->where('current', true)->exists());
        $this->assertEquals(180.0, (float) $this->weaningBatch->fresh()->current_weight);

        // The weighed calf closed its weaning weight at once; the other one is pending.
        $this->assertSame('WEIGHED', MilestoneWeighing::where('caravan_id', $weighed->id)->value('status'));
        $this->assertSame(0, MilestoneWeighing::where('caravan_id', $weighed->id)->value('elapsed_days'));
        $pending = $this->apiAs('GET', '/milestone-weighings/pending?milestone=WEANING')->assertOk();
        $this->assertSame(['WW-03'], array_column($pending->json('calves'), 'identification'));
        $this->assertSame('ON_TIME', $pending->json('calves.0.stage'));
        $this->assertSame(now()->addDays(15)->toDateString(), $pending->json('calves.0.weigh_by'));
        // Weighing later is normal work: nothing is raised.
        $this->assertSame(0, MilestoneWeighingIncident::count());
    }

    public function test_the_weaning_weight_taken_later_keeps_its_days_and_stage(): void
    {
        $calf = $this->nursingCalf('WW-04', 'M');
        $this->register([$calf], ['weaning_date' => now()->subDays(5)->toDateString()])->assertStatus(201);

        // Before the weaning, or a calf that is not pending, is refused.
        $this->apiAs('POST', '/milestone-weighings/weights', [
            'weighing_date' => now()->subDays(6)->toDateString(),
            'weights' => [['caravan_id' => $calf->id, 'weight' => 175]],
        ])->assertStatus(422)->assertJsonPath('code', 'OUT_OF_WINDOW');
        $other = $this->nursingCalf('WW-05', 'H');
        $this->apiAs('POST', '/milestone-weighings/weights', [
            'weighing_date' => now()->toDateString(),
            'weights' => [['caravan_id' => $other->id, 'weight' => 160]],
        ])->assertStatus(422)->assertJsonPath('code', 'NOT_PENDING');

        $this->apiAs('POST', '/milestone-weighings/weights', [
            'weighing_date' => now()->toDateString(),
            'weights' => [['caravan_id' => $calf->id, 'weight' => 175]],
        ])->assertOk()->assertJsonPath('recorded', 1);

        $weight = CaravanWeight::where('caravan_id', $calf->id)->where('current', true)->first();
        $this->assertEquals(175.0, (float) $weight->weight);
        $this->assertSame(WeighingType::idOf(WeighingTypeCode::WEANING), (int) $weight->weighing_type_id);
        $milestone = MilestoneWeighing::where('caravan_id', $calf->id)->first();
        $this->assertSame('WEIGHED', $milestone->status);
        $this->assertSame(5, $milestone->elapsed_days);
        $this->assertSame('CRITICAL', $milestone->stage);
        $this->assertSame([], $this->apiAs('GET', '/milestone-weighings/pending')->json('calves'));
    }

    public function test_a_control_weighing_within_the_scale_becomes_the_weaning_weight(): void
    {
        $calf = $this->nursingCalf('WW-06', 'M');
        $this->register([$calf], ['weaning_date' => now()->subDays(2)->toDateString()])->assertStatus(201);

        app(CaravanWeighingRecorder::class)->record($calf->id, WeighingReading::typical(170, now(), WeighingTypeCode::CONTROL, WeighingSource::MANUAL));

        $this->assertSame([], $this->apiAs('GET', '/milestone-weighings/pending')->json('calves'));
        $this->assertSame(WeighingType::idOf(WeighingTypeCode::WEANING), (int) CaravanWeight::where('caravan_id', $calf->id)->value('weighing_type_id'));
        $this->assertSame('LATE', MilestoneWeighing::where('caravan_id', $calf->id)->value('stage'));
    }

    public function test_past_the_scale_the_weight_is_lost_and_an_incident_is_raised(): void
    {
        $calf = $this->nursingCalf('WW-07', 'M', null, now()->subMonths(9)->toDateString());
        $this->register([$calf], ['weaning_date' => now()->subDays(16)->toDateString()])->assertStatus(201);

        $this->assertSame([], $this->apiAs('GET', '/milestone-weighings/pending')->json('calves'));
        $this->assertSame('EXPIRED', MilestoneWeighing::where('caravan_id', $calf->id)->value('status'));
        $incident = MilestoneWeighingIncident::firstOrFail();
        $this->assertSame('EXPIRED', $incident->type);
        $this->assertStringContainsString('WW-07', $incident->detail);

        // A weighing now is a control, not the weaning weight.
        app(CaravanWeighingRecorder::class)->record($calf->id, WeighingReading::typical(190, now(), WeighingTypeCode::CONTROL, WeighingSource::MANUAL));
        $this->assertSame(WeighingType::idOf(WeighingTypeCode::CONTROL), (int) CaravanWeight::where('caravan_id', $calf->id)->value('weighing_type_id'));

        $this->apiAs('POST', "/milestone-weighings/incidents/{$incident->id}/resolve", ['resolution' => 'Se pesó tarde, como control.'])->assertOk();
        $this->assertSame('RESOLVED', $incident->fresh()->status);
    }

    public function test_a_declared_scale_problem_is_raised_and_settles_when_weighed(): void
    {
        $first = $this->nursingCalf('WW-10', 'M');
        $second = $this->nursingCalf('WW-11', 'H');
        $this->register([$first, $second], [
            'weighing_incident' => ['type' => 'SCALE_BROKEN', 'detail' => 'Se cortó la celda de carga.'],
        ])->assertStatus(201);

        $incident = MilestoneWeighingIncident::firstOrFail();
        $this->assertSame('SCALE_BROKEN', $incident->type);
        $this->assertStringContainsString('2 crías quedaron sin peso de destete', $incident->detail);
        $open = $this->apiAs('GET', '/milestone-weighings/incidents?status=OPEN')->assertOk();
        $this->assertSame(2, $open->json('incidents.0.pending_count'));

        $this->apiAs('POST', '/milestone-weighings/weights', [
            'weighing_date' => now()->toDateString(),
            'weights' => [['caravan_id' => $first->id, 'weight' => 170], ['caravan_id' => $second->id, 'weight' => 165]],
        ])->assertOk();

        $this->assertSame('RESOLVED', $incident->fresh()->status);
    }

    public function test_the_company_sets_its_own_scale(): void
    {
        $this->apiAs('PUT', '/settings/milestone-weighing-windows', ['windows' => [
            ['milestone' => 'WEANING', 'on_time_days' => 3, 'late_days' => 2, 'critical_days' => 5, 'last_warning_days' => 10],
        ]])->assertStatus(422)->assertJsonPath('code', 'INVALID_WINDOW');

        $this->apiAs('PUT', '/settings/milestone-weighing-windows', ['windows' => [
            ['milestone' => 'WEANING', 'on_time_days' => 1, 'late_days' => 2, 'critical_days' => 5, 'last_warning_days' => 10],
        ]])->assertOk();

        $calf = $this->nursingCalf('WW-12', 'M', null, now()->subMonths(9)->toDateString());
        $this->register([$calf], ['weaning_date' => now()->subDays(11)->toDateString()])->assertStatus(201);
        $this->assertSame([], $this->apiAs('GET', '/milestone-weighings/pending')->json('calves'));
        $this->assertSame('EXPIRED', MilestoneWeighing::where('caravan_id', $calf->id)->value('status'));
    }

    public function test_an_order_executed_without_weights_needs_the_declaration(): void
    {
        $calf = $this->nursingCalf('WW-08', 'M');
        $id = (int) $this->emitSingle([$calf])->assertStatus(201)->json('id');

        $this->apiAs('POST', "/weaning-orders/{$id}/execute", ['not_weighed_rest' => false])
            ->assertStatus(422)
            ->assertJsonPath('row_errors.0.errors.0.code', 'WEIGHT_MISSING');

        $this->apiAs('POST', "/weaning-orders/{$id}/execute", ['not_weighed_rest' => true])->assertStatus(201);
        $this->assertTrue((bool) WeaningOrderAnimal::where('caravan_id', $calf->id)->value('not_weighed'));
    }

    public function test_an_ai_weaning_without_weights_asks_and_records_only_when_told(): void
    {
        $this->nursingCalf('WW-09', 'M');
        $payload = [
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'target_batch_id' => $this->weaningBatch->id]],
            'calves' => [['caravan' => 'WW-09']],
        ];

        $check = $this->apiAs('POST', '/weaning-orders/ai-register', [...$payload, 'dry_run' => true, 'not_weighed_rest' => false]);
        $check->assertOk();
        $this->assertSame(['WEIGHT_MISSING'], array_column($check->json('data.problems'), 'kind'));

        $done = $this->apiAs('POST', '/weaning-orders/ai-register', [...$payload, 'not_weighed_rest' => true]);
        $done->assertStatus(201);
        $this->assertTrue($done->json('data.results.0.not_weighed'));
        $this->assertSame('PENDING', MilestoneWeighing::where('caravan_id', Caravan::where('identification', 'WW-09')->value('id'))->value('status'));
    }

    /**
     * @param Caravan[] $calves
     * @param array<string, mixed> $overrides
     */
    public function test_an_ai_weighing_of_a_calf_weighed_later_says_it_is_the_weaning_weight(): void
    {
        $calf = $this->nursingCalf('WW-12', 'M');
        $this->register([$calf], ['weaning_date' => now()->subDays(2)->toDateString()])->assertStatus(201);

        $result = $this->apiAs('POST', "/caravans/{$calf->id}/ai-weighing", [
            'weight' => 171,
            'weighing_date' => now()->toDateString(),
            'acknowledge_warnings' => true,
        ])->assertCreated();

        $result->assertJsonPath('data.milestone_weight.milestone', 'WEANING')
            ->assertJsonPath('data.milestone_weight.label', 'peso de destete')
            ->assertJsonPath('data.milestone_weight.elapsed_days', 2)
            ->assertJsonPath('data.milestone_weight.stage', 'LATE');
        $this->assertSame(WeighingType::idOf(WeighingTypeCode::WEANING), (int) CaravanWeight::where('caravan_id', $calf->id)->latest('id')->value('weighing_type_id'));

        // A weighing of a calf with nothing pending is a plain control.
        $again = $this->apiAs('POST', "/caravans/{$calf->id}/ai-weighing", [
            'weight' => 175,
            'weighing_date' => now()->toDateString(),
            'acknowledge_warnings' => true,
        ])->assertCreated();
        $this->assertNull($again->json('data.milestone_weight'));
    }

    public function test_a_caravan_tells_what_a_weighing_would_count_as(): void
    {
        $calf = $this->nursingCalf('WW-13', 'M');
        $this->register([$calf], ['weaning_date' => now()->subDays(2)->toDateString()])->assertStatus(201);

        $this->apiAs('GET', "/caravans/{$calf->id}/milestone-weighing")->assertOk()
            ->assertJsonPath('data.milestone', 'WEANING')
            ->assertJsonPath('data.label', 'peso de destete')
            ->assertJsonPath('data.counts_until', now()->subDays(2)->addDays(15)->toDateString())
            ->assertJsonPath('data.elapsed_days', 2)
            ->assertJsonPath('data.days_left', 13)
            ->assertJsonPath('data.stage', 'LATE')
            ->assertJsonPath('data.counts_as_milestone', true);

        // Once weighed there is nothing to tell.
        app(CaravanWeighingRecorder::class)->record($calf->id, WeighingReading::typical(170, now(), WeighingTypeCode::CONTROL, WeighingSource::MANUAL));
        $this->assertNull($this->apiAs('GET', "/caravans/{$calf->id}/milestone-weighing")->assertOk()->json('data'));
    }

    public function test_a_lost_weaning_weight_is_told_only_while_it_is_recent(): void
    {
        $recent = $this->nursingCalf('WW-14', 'M', null, now()->subMonths(9)->toDateString());
        $old = $this->nursingCalf('WW-15', 'M', null, now()->subMonths(9)->toDateString());
        $this->register([$recent], ['weaning_date' => now()->subDays(20)->toDateString()])->assertStatus(201);
        $this->register([$old], ['weaning_date' => now()->subDays(40)->toDateString()])->assertStatus(201);

        $this->apiAs('GET', "/caravans/{$recent->id}/milestone-weighing")->assertOk()
            ->assertJsonPath('data.stage', 'EXPIRED')
            ->assertJsonPath('data.counts_as_milestone', false)
            ->assertJsonPath('data.counts_until', now()->subDays(5)->toDateString());

        // Past one more scale it is a plain control: no warning.
        $this->assertNull($this->apiAs('GET', "/caravans/{$old->id}/milestone-weighing")->assertOk()->json('data'));
    }

    private function register(array $calves, array $overrides = [])
    {
        return $this->apiAs('POST', '/weaning-orders/register', [
            'destination_mode' => 'single',
            'weaning_date' => now()->toDateString(),
            'destinations' => [['key' => 'd1', 'label' => '', 'target_batch_id' => $this->weaningBatch->id]],
            'animals' => array_map(fn (Caravan $c) => ['caravan_id' => $c->id, 'destination_key' => 'd1'], $calves),
            ...$overrides,
        ]);
    }

    private function birthWeight(Caravan $calf, float $kg): void
    {
        CaravanWeight::create([
            'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::BIRTH),
            'caravan_id' => $calf->id,
            'weight' => $kg,
            'current' => true,
            'source' => WeighingSource::BIRTH->value,
            'weighing_date' => now()->subMonths(7)->toDateString(),
        ]);
    }
}
