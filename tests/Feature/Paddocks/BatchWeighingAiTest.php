<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanWeight;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderMale;
use App\Models\WeighingOrder;
use App\Models\WeighingType;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * «Pesar lote» from an AI channel: reviewed against the batch and its history, then recorded as the
 * same order the screen creates. The batch here is in no paddock: a weighing does not need one.
 */
class BatchWeighingAiTest extends PaddockTestCase
{
    private Batch $vientres;

    /** @var array<string, list<Caravan>> */
    private array $animals = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->vientres = $this->batch('Vientres');
        $this->herd('VAC', 'VACA', 'H', 3, 448);
        $this->herd('TMA', 'TERNERO', 'M', 2, 90);
        $this->herd('THE', 'TERNERO', 'H', 2, 78);
    }

    private function herd(string $prefix, string $category, string $sex, int $heads, ?float $kg, ?Batch $batch = null): void
    {
        for ($i = 1; $i <= $heads; $i++) {
            $caravan = $this->animal("{$prefix}-{$i}", $batch ?? $this->vientres, $category, $sex);
            if ($kg !== null) {
                CaravanWeight::create([
                    'caravan_id' => $caravan->id,
                    'weighing_type_id' => WeighingType::query()->value('id'),
                    'weight' => $kg,
                    'current' => true,
                    'weighing_date' => now()->subDays(6)->toDateString(),
                ]);
            }
            $this->animals[$prefix][] = $caravan;
        }
    }

    /** @return array<string, mixed> */
    private function row(string $category, int $heads, float $kg, ?string $sex = null): array
    {
        return [
            'category_id' => (int) AnimalCategory::where('code', $category)->value('id'),
            'head_count' => $heads,
            'average_weight' => $kg,
            ...($sex !== null ? ['sex' => $sex] : []),
        ];
    }

    /** @param list<array<string, mixed>> $averages */
    private function weigh(array $averages, bool $dryRun = false, ?string $date = null, ?Batch $batch = null): TestResponse
    {
        return $this->api('POST', '/batches/'.($batch ?? $this->vientres)->id.'/ai-weighings', [
            'weighing_type' => 'BATCH_AVERAGE',
            'weighing_date' => $date ?? now()->toDateString(),
            'entry' => 'BY_CATEGORY',
            'averages' => $averages,
            'dry_run' => $dryRun,
        ]);
    }

    private function current(Caravan $caravan): float
    {
        return (float) CaravanWeight::where('caravan_id', $caravan->id)->where('current', true)->value('weight');
    }

    public function test_the_review_tells_each_row_and_what_keeps_its_weight_and_writes_nothing(): void
    {
        $review = $this->weigh([$this->row('VACA', 3, 450), $this->row('TERNERO', 2, 92, 'M')], dryRun: true)->assertOk();

        $rows = collect($review->json('rows'))->keyBy('label');
        $this->assertEqualsWithDelta(448.0, $rows['Vaca Adulta']['current_average_kg'], 0.01);
        $this->assertEqualsWithDelta(450.0, $rows['Vaca Adulta']['new_average_kg'], 0.01);
        $this->assertEqualsWithDelta(90.0, $rows['Ternero · machos']['current_average_kg'], 0.01);
        $this->assertSame(['Ternero · hembras'], collect($review->json('untouched'))->pluck('label')->all());
        $this->assertSame([], $review->json('warnings'));
        $this->assertArrayNotHasKey('already_recorded', $review->json());

        $this->assertSame(0, WeighingOrder::count());
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_calves_weighed_together_are_one_row_and_leave_no_sex_untouched(): void
    {
        $review = $this->weigh([$this->row('TERNERO', 4, 86)], dryRun: true)->assertOk();

        $this->assertSame('Ternero', $review->json('rows.0.label'));
        $this->assertEqualsWithDelta(84.0, $review->json('rows.0.current_average_kg'), 0.01);
        $this->assertSame(['Vaca Adulta'], collect($review->json('untouched'))->pluck('label')->all());
    }

    public function test_the_confirmed_weighing_reaches_each_animal_and_leaves_one_trace(): void
    {
        $this->weigh([$this->row('VACA', 3, 450), $this->row('TERNERO', 2, 92, 'M')])
            ->assertCreated()
            ->assertJsonPath('batch_name', 'Vientres')
            ->assertJsonPath('weighed_count', 5);

        $this->assertEqualsWithDelta(450.0, $this->current($this->animals['VAC'][2]), 0.01);
        $this->assertEqualsWithDelta(92.0, $this->current($this->animals['TMA'][0]), 0.01);
        $this->assertEqualsWithDelta(78.0, $this->current($this->animals['THE'][0]), 0.01);

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['batch.weighing', 'Vientres'], [$trace->action, $trace->subject_label]);
        $this->assertStringStartsWith('Vaca Adulta 450 kg (3 cab.) · Ternero · machos 92 kg (2 cab.) · PS-', $trace->summary);
    }

    public function test_a_weight_hard_to_believe_is_warned_and_can_still_be_recorded(): void
    {
        $review = $this->weigh([$this->row('VACA', 3, 84)], dryRun: true)->assertOk();

        $this->assertCount(1, $review->json('warnings'));
        $this->assertStringContainsString('Vaca Adulta: pesaban 448 kg', $review->json('warnings.0'));
        $this->assertStringContainsString('-60,7 kg/día', $review->json('warnings.0'));

        $this->weigh([$this->row('VACA', 3, 84)])->assertCreated();
    }

    public function test_the_same_weighing_twice_is_refused_and_another_of_the_day_is_warned(): void
    {
        $this->weigh([$this->row('VACA', 3, 450)])->assertCreated();

        foreach ([true, false] as $dryRun) {
            $this->weigh([$this->row('VACA', 3, 450)], $dryRun)
                ->assertStatus(422)
                ->assertJsonPath('code', 'WEIGHING_ALREADY_RECORDED');
        }
        $this->assertSame(1, WeighingOrder::count());

        $warnings = $this->weigh([$this->row('VACA', 3, 452)], dryRun: true)->assertOk()->json('warnings');
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('con 450 kg de promedio', $warnings[0]);
    }

    public function test_a_weighing_before_the_last_one_is_told_and_does_not_become_the_current(): void
    {
        $date = now()->subDays(10)->toDateString();

        $this->assertStringContainsString('ya hay una pesada posterior', $this->weigh([$this->row('VACA', 3, 440)], true, $date)->assertOk()->json('warnings.0'));
        $this->weigh([$this->row('VACA', 3, 440)], date: $date)->assertCreated();

        $this->assertEqualsWithDelta(448.0, $this->current($this->animals['VAC'][0]), 0.01);
    }

    public function test_part_of_a_category_a_future_day_or_an_external_batch_record_nothing(): void
    {
        $this->weigh([$this->row('VACA', 2, 450)], dryRun: true)
            ->assertStatus(422)
            ->assertJsonPath('message', 'El pesaje declara 2 cabezas de Vaca Adulta y el lote tiene 3. Faltan 1: pesalas o revisá el conteo.');
        $this->weigh([$this->row('VACA', 3, 450)], date: now()->addDays(2)->toDateString())->assertStatus(422);

        $external = $this->batch('De terceros', farmId: $this->externalFarm()->id);
        $this->weigh([$this->row('VACA', 1, 450)], batch: $external)
            ->assertStatus(422)
            ->assertJsonPath('code', 'EXTERNAL_BATCH');

        $this->assertSame(0, WeighingOrder::count());
    }

    public function test_bulls_out_on_a_service_are_not_reviewed(): void
    {
        $torada = $this->batch('Torada');
        $this->herd('TOR', 'TORO', 'M', 2, 760, $torada);
        $order = ServiceOrder::create([
            'company_id' => $this->company->id,
            'code' => 'SO-TEST-1',
            'status' => 'APPROVED',
            'planned_start_date' => now()->toDateString(),
        ]);
        ServiceOrderMale::create(['service_order_id' => $order->id, 'male_caravan_id' => $this->animals['TOR'][0]->id, 'status' => 'ACTIVE']);

        $this->weigh([$this->row('TORO', 1, 765)], dryRun: true, batch: $torada)->assertOk()->assertJsonPath('rows.0.heads', 1);
    }
}
