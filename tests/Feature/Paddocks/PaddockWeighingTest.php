<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\BatchWeight;
use App\Models\Caravan;
use App\Models\CaravanWeight;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderMale;
use App\Models\WeighingOrder;
use App\Models\WeighingOrderCategoryAverage;
use App\Models\WeighingType;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * «Pesar potrero»: every batch of a paddock weighed in one pass. One order keeps the pass; the weight
 * belongs to each batch and its caravans, one average per category of each batch.
 */
class PaddockWeighingTest extends PaddockTestCase
{
    private Paddock $norte;

    private Batch $vientres;

    private Batch $recria;

    /** @var array<string, list<Caravan>> */
    private array $animals = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->norte = $this->paddock('Norte');
        $this->vientres = $this->batch('Vientres');
        $this->recria = $this->batch('Recría');
        $this->herd('VAC', $this->vientres, 'VACA', 3, 430);
        $this->herd('TPIE', $this->vientres, 'TERNERO', 2, 66);
        $this->herd('TDES', $this->recria, 'TERNERO', 2, 207);
        foreach ([$this->vientres, $this->recria] as $batch) {
            $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $this->norte->id, 'date' => now()->toDateString()])->assertOk();
        }
    }

    private function herd(string $prefix, Batch $batch, string $category, int $heads, float $kg, string $sex = 'H'): void
    {
        for ($i = 1; $i <= $heads; $i++) {
            $caravan = $this->animal("{$prefix}-{$i}", $batch, $category, $sex);
            CaravanWeight::create([
                'caravan_id' => $caravan->id,
                'weighing_type_id' => WeighingType::query()->value('id'),
                'weight' => $kg,
                'current' => true,
                'weighing_date' => now()->subMonth()->toDateString(),
            ]);
            $this->animals[$prefix][] = $caravan;
        }
    }

    private function category(string $code): int
    {
        return (int) AnimalCategory::where('code', $code)->value('id');
    }

    private function weigh(array $body): TestResponse
    {
        return $this->api('POST', "/paddocks/{$this->norte->id}/weighings", [
            'weighing_type' => 'BATCH_AVERAGE',
            'weighing_date' => now()->toDateString(),
            ...$body,
        ]);
    }

    private function current(Caravan $caravan): float
    {
        return (float) CaravanWeight::where('caravan_id', $caravan->id)->where('current', true)->value('weight');
    }

    public function test_the_composition_lists_each_category_of_each_batch(): void
    {
        $rows = collect($this->api('GET', "/paddocks/{$this->norte->id}/weighing-composition")->assertOk()->json());

        $this->assertCount(3, $rows);
        $calves = $rows->where('category_id', $this->category('TERNERO'))->keyBy('batch_name');
        $this->assertSame(2, $calves['Vientres']['heads']);
        $this->assertEqualsWithDelta(66.0, $calves['Vientres']['average_kg'], 0.01);
        $this->assertEqualsWithDelta(207.0, $calves['Recría']['average_kg'], 0.01);
    }

    public function test_one_order_gives_each_category_of_each_batch_its_own_average(): void
    {
        $response = $this->weigh([
            'entry' => 'BY_CATEGORY',
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('VACA'), 'head_count' => 3, 'average_weight' => 448],
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 2, 'average_weight' => 82],
            ],
        ])->assertCreated();

        $response->assertJsonPath('paddock_id', $this->norte->id)
            ->assertJsonPath('paddock_name', 'Norte')
            ->assertJsonPath('batch_id', null)
            ->assertJsonPath('weighed_count', 5)
            ->assertJsonPath('average_weight', null)
            ->assertJsonPath('category_averages.0.batch_name', 'Vientres');

        $this->assertSame(1, WeighingOrder::count());
        $this->assertEqualsWithDelta(448.0, $this->current($this->animals['VAC'][0]), 0.01);
        $this->assertEqualsWithDelta(82.0, $this->current($this->animals['TPIE'][1]), 0.01);
        // A batch left empty keeps its weights and gets no point on its curve.
        $this->assertEqualsWithDelta(207.0, $this->current($this->animals['TDES'][0]), 0.01);
        $this->assertSame(1, BatchWeight::where('batch_id', $this->vientres->id)->where('weighing_order_id', $response->json('id'))->count());
        $this->assertSame(0, BatchWeight::where('batch_id', $this->recria->id)->count());
    }

    public function test_calves_of_two_batches_weighed_together_share_one_average(): void
    {
        $this->weigh([
            'entry' => 'BY_CATEGORY',
            'averages' => [
                ['batch_ids' => [$this->vientres->id, $this->recria->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 4, 'average_weight' => 140],
            ],
        ])->assertCreated();

        $rows = WeighingOrderCategoryAverage::orderBy('batch_id')->get();
        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(fn ($r) => $r->weighed_together && $r->head_count === 2));
        $this->assertEqualsWithDelta(140.0, $this->current($this->animals['TDES'][0]), 0.01);
        $this->assertEqualsWithDelta(140.0, $this->current($this->animals['TPIE'][0]), 0.01);
    }

    public function test_cages_declare_batch_and_category(): void
    {
        $response = $this->weigh([
            'weighing_type' => 'BATCH_CONTROL',
            'entry' => 'LOADS',
            'groups' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('VACA'), 'head_count' => 2, 'gross_weight' => 900],
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('VACA'), 'head_count' => 1, 'gross_weight' => 480],
                ['batch_ids' => [$this->recria->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 2, 'gross_weight' => 440],
            ],
        ])->assertCreated();

        $this->assertEqualsWithDelta(460.0, $this->current($this->animals['VAC'][2]), 0.01);
        $this->assertEqualsWithDelta(220.0, $this->current($this->animals['TDES'][1]), 0.01);
        $this->assertCount(3, $response->json('groups'));
        $this->assertCount(2, $response->json('category_averages'));

        // The batch sees only its part of the pass.
        $recria = $this->api('GET', "/batches/{$this->recria->id}/weighing-orders")->assertOk();
        $recria->assertJsonCount(1)
            ->assertJsonCount(1, '0.groups')
            ->assertJsonCount(1, '0.category_averages')
            ->assertJsonPath('0.total_heads', 2)
            ->assertJsonPath('0.weighed_count', 2);
    }

    public function test_a_row_that_does_not_cover_its_heads_writes_nothing(): void
    {
        $this->weigh([
            'entry' => 'BY_CATEGORY',
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('VACA'), 'head_count' => 2, 'average_weight' => 448],
            ],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'GROUP_COVERAGE_MISMATCH')
            ->assertJsonPath('message', 'El pesaje declara 2 cabezas de Vaca Adulta y Vientres tiene 3. Faltan 1: pesalas o revisá el conteo.');

        $this->assertSame(0, WeighingOrder::count());
    }

    public function test_a_batch_outside_the_paddock_or_a_category_twice_is_refused(): void
    {
        $other = $this->batch('Invernada');
        $this->animal('INV-1', $other, 'NOVILLO', 'M');

        $this->weigh([
            'entry' => 'BY_CATEGORY',
            'averages' => [['batch_ids' => [$other->id], 'category_id' => $this->category('NOVILLO'), 'head_count' => 1, 'average_weight' => 380]],
        ])->assertStatus(422)->assertJsonPath('code', 'BATCH_NOT_IN_PADDOCK');

        $this->weigh([
            'entry' => 'BY_CATEGORY',
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 2, 'average_weight' => 80],
                ['batch_ids' => [$this->vientres->id, $this->recria->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 4, 'average_weight' => 140],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_GROUP');

        $this->assertSame(0, WeighingOrder::count());
    }

    public function test_bulls_out_on_a_service_are_not_weighed_with_their_batch(): void
    {
        $torada = $this->batch('Torada');
        $home = $this->animal('TR-1', $torada, 'TORO', 'M');
        $away = $this->animal('TR-2', $torada, 'TORO', 'M');
        $order = ServiceOrder::create([
            'company_id' => $this->company->id,
            'code' => 'SO-TEST-1',
            'status' => 'APPROVED',
            'planned_start_date' => now()->toDateString(),
        ]);
        ServiceOrderMale::create(['service_order_id' => $order->id, 'male_caravan_id' => $away->id, 'status' => 'ACTIVE']);

        $this->api('POST', '/weighing-orders/register-batch', [
            'batch_id' => $torada->id,
            'weighing_type' => 'BATCH_AVERAGE',
            'weighing_date' => now()->toDateString(),
            'entry' => 'BY_CATEGORY',
            'averages' => [['category_id' => $this->category('TORO'), 'head_count' => 1, 'average_weight' => 760]],
        ])->assertCreated();

        $this->assertEqualsWithDelta(760.0, $this->current($home), 0.01);
        $this->assertSame(0, CaravanWeight::where('caravan_id', $away->id)->count());
    }

    public function test_the_ai_review_writes_nothing_and_warns_when_weighed_together_far_apart(): void
    {
        $review = $this->api('POST', "/paddocks/{$this->norte->id}/ai-weighings", [
            'weighing_type' => 'BATCH_AVERAGE',
            'weighing_date' => now()->toDateString(),
            'entry' => 'BY_CATEGORY',
            'dry_run' => true,
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('VACA'), 'head_count' => 3, 'average_weight' => 448],
                ['batch_ids' => [$this->vientres->id, $this->recria->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 4, 'average_weight' => 140],
            ],
        ])->assertOk();

        $rows = collect($review->json('rows'))->keyBy(fn (array $r) => "{$r['batch_name']} {$r['category_name']}");
        $this->assertEqualsWithDelta(430.0, $rows['Vientres Vaca Adulta']['current_average_kg'], 0.01);
        $this->assertEqualsWithDelta(448.0, $rows['Vientres Vaca Adulta']['new_average_kg'], 0.01);
        $this->assertTrue($rows['Recría Ternero']['weighed_together']);
        $this->assertSame([], $review->json('untouched'));
        $this->assertStringContainsString('pesan hoy muy distinto', $review->json('warnings.0'));

        $this->assertSame(0, WeighingOrder::count());
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_the_ai_review_warns_of_an_average_the_history_makes_hard_to_believe(): void
    {
        $review = $this->api('POST', "/paddocks/{$this->norte->id}/ai-weighings", [
            'weighing_type' => 'BATCH_AVERAGE',
            'weighing_date' => now()->toDateString(),
            'entry' => 'BY_CATEGORY',
            'dry_run' => true,
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('VACA'), 'head_count' => 3, 'average_weight' => 48],
                ['batch_ids' => [$this->recria->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 2, 'average_weight' => 215],
            ],
        ])->assertOk();

        $this->assertCount(1, $review->json('warnings'));
        $this->assertStringStartsWith('Vientres · Vaca Adulta: pesaban 430 kg', $review->json('warnings.0'));
    }

    public function test_a_confirmed_ai_weighing_is_traced_once_per_batch(): void
    {
        $this->api('POST', "/paddocks/{$this->norte->id}/ai-weighings", [
            'weighing_type' => 'BATCH_AVERAGE',
            'weighing_date' => now()->toDateString(),
            'entry' => 'BY_CATEGORY',
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('VACA'), 'head_count' => 3, 'average_weight' => 448],
                ['batch_ids' => [$this->recria->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 2, 'average_weight' => 215],
            ],
        ])->assertCreated();

        $traces = DB::table('ai_client_writes')->orderBy('subject_label')->get();
        $this->assertSame(['Recría', 'Vientres'], $traces->pluck('subject_label')->all());
        $this->assertSame(['paddock.weighing'], $traces->pluck('action')->unique()->values()->all());
        $this->assertStringStartsWith('Vaca Adulta 448 kg (3 cab.) · PS-', $traces[1]->summary);
        $this->assertStringContainsString('en Norte', $traces[1]->summary);
        $this->assertEqualsWithDelta(215.0, $this->current($this->animals['TDES'][0]), 0.01);
    }

    public function test_calves_of_both_sexes_come_one_row_per_sex_and_each_sex_gets_its_average(): void
    {
        $this->herd('TMAC', $this->vientres, 'TERNERO', 2, 70, 'M');
        $ternero = $this->category('TERNERO');

        $rows = collect($this->api('GET', "/paddocks/{$this->norte->id}/weighing-composition")->assertOk()->json())
            ->where('batch_name', 'Vientres')->where('category_id', $ternero)->keyBy('sex');
        $this->assertSame([2, 2], [$rows['M']['heads'], $rows['H']['heads']]);
        $this->assertNull(collect($this->api('GET', "/paddocks/{$this->norte->id}/weighing-composition")->json())->firstWhere('category_name', 'Vaca Adulta')['sex']);

        // Males of Vientres alone; females of Vientres and Recría weighed together.
        $this->weigh([
            'entry' => 'BY_CATEGORY',
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $ternero, 'sex' => 'M', 'head_count' => 2, 'average_weight' => 90],
                ['batch_ids' => [$this->vientres->id, $this->recria->id], 'category_id' => $ternero, 'sex' => 'H', 'head_count' => 4, 'average_weight' => 140],
            ],
        ])->assertCreated()->assertJsonPath('category_averages.0.label', 'Ternero · machos');

        $this->assertEqualsWithDelta(90.0, $this->current($this->animals['TMAC'][0]), 0.01);
        $this->assertEqualsWithDelta(140.0, $this->current($this->animals['TPIE'][1]), 0.01);
        $this->assertEqualsWithDelta(140.0, $this->current($this->animals['TDES'][0]), 0.01);
    }

    public function test_the_ai_review_tells_each_sex_and_counts_both_together_as_one_row(): void
    {
        $this->herd('TMAC', $this->vientres, 'TERNERO', 2, 70, 'M');

        $review = $this->api('POST', "/paddocks/{$this->norte->id}/ai-weighings", [
            'weighing_type' => 'BATCH_AVERAGE',
            'weighing_date' => now()->toDateString(),
            'entry' => 'BY_CATEGORY',
            'dry_run' => true,
            'averages' => [
                ['batch_ids' => [$this->vientres->id], 'category_id' => $this->category('TERNERO'), 'head_count' => 4, 'average_weight' => 82],
            ],
        ])->assertOk();

        $this->assertSame('Ternero', $review->json('rows.0.label'));
        $this->assertEqualsWithDelta(68.0, $review->json('rows.0.current_average_kg'), 0.01);
        $untouched = collect($review->json('untouched'))->pluck('label', 'batch_name')->all();
        $this->assertEqualsCanonicalizing(['Vientres' => 'Vaca Adulta', 'Recría' => 'Ternero · hembras'], $untouched);
    }
}
