<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Batch;
use App\Models\CaravanGestation;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderHistory;
use App\Models\ServiceOrderIncident;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Heifers left three days with other bulls without planning it, then served by their own bull: one
 * tacto, in their service, and the user says when the ones that came pregnant did it.
 *
 * The cows' service (BULL_1, BULL_3) starts 160 days ago in Norte; the heifers are there from day
 * -150 to -147; their own service (BULL_2) starts 120 days ago in Este. The tacto is today.
 */
class TactoInTwoOrdersTest extends ServiceFieldTestCase
{
    private Paddock $north;
    private Paddock $east;
    private Batch $cows;
    private Batch $heifers;
    private int $first;
    private int $second;
    /** @var list<int> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = $this->paddock('Norte');
        $this->east = $this->paddock('Este');
        $this->cows = $this->batch('Vientres', $this->cria, $this->north, 2);
        $this->heifers = $this->batch('Vaquillonas 1', $this->recria, $this->east, 4);
        $this->ids = $this->femaleIds($this->heifers);
        $this->first = (int) $this->start($this->cows, [self::BULL_1, self::BULL_3], day: -160)->assertStatus(201)->json('id');
        $this->move($this->heifers, $this->north, day: -150, decisions: $this->answer("batch:{$this->heifers->id}", 'ACCEPT'))->assertOk();
        $this->move($this->heifers, $this->east, day: -147)->assertOk();
        $this->second = (int) $this->start($this->heifers, [self::BULL_2], day: -120)->assertStatus(201)->json('id');
        $this->apiAs('POST', "/service-orders/{$this->second}/close-service", ['withdrawal_date' => $this->day(-30)])->assertSuccessful();
    }

    public function test_the_tacto_is_loaded_in_her_service_and_the_other_order_is_told(): void
    {
        $detail = $this->detail($this->first);
        $this->assertSame(['id' => $this->second, 'code' => $this->code($this->second), 'kind' => 'LOAD_THERE'], $detail[$this->ids[0]]['other_order']);
        $this->tacto($this->first, $this->ids[0], 3)->assertStatus(422)->assertSee($this->code($this->second));

        $this->tacto($this->second, $this->ids[0], 3)->assertSuccessful();
        $this->tacto($this->second, $this->ids[1], null)->assertSuccessful();

        foreach ([0, 1] as $i) {
            $row = $this->femaleRow($this->first, $this->ids[$i]);
            $this->assertSame(['NOT_DIAGNOSED', 'CHECKED_IN_OTHER_ORDER'], [$row->reproductive_status, $row->not_diagnosed_reason]);
        }
        $this->assertSame('CHECKED_THERE', $this->detail($this->first)[$this->ids[0]]['other_order']['kind']);
        // Every bull she was with, and nobody confirmed: there were two services.
        $this->assertEqualsCanonicalizing([$this->bull(self::BULL_1)->id, $this->bull(self::BULL_2)->id, $this->bull(self::BULL_3)->id], array_keys($this->siresOf($this->ids[0])));
        $this->assertNotContains(true, $this->siresOf($this->ids[0]));
    }

    public function test_months_of_the_first_days_are_asked_at_the_closing_and_not_warned_before(): void
    {
        $this->tacto($this->second, $this->ids[0], 5)->assertSuccessful()->assertJsonPath('conception_warning', null);
        $this->assertSame(0, ServiceOrderIncident::count());

        $close = $this->closing([[1, 5], [2, 3], [3, null]]);
        $questions = $this->apiAs('POST', "/service-orders/{$this->second}/closing-preview", $close)->assertOk()->json('data.conception_questions');
        $this->assertCount(1, $questions);
        $this->assertSame('2 hembras están preñadas de 5 meses', $questions[0]['title']);
        $this->assertEqualsCanonicalizing([$this->ids[0], $this->ids[1]], array_column($questions[0]['females'], 'caravan_id'));
        $this->assertStringStartsWith('En Norte, cuando estuvieron con ', $questions[0]['options'][0]['label']);
        $this->assertStringContainsString(self::BULL_2, $questions[0]['options'][1]['label']);

        $this->close($close)->assertStatus(422)->assertJsonValidationErrors("conception_origins.{$questions[0]['key']}");
        $this->assertSame('BULLS_WITHDRAWN', $this->statusOf($this->second));
        $this->assertSame('UNCHECKED', $this->femaleRow($this->second, $this->ids[1])->reproductive_status);
    }

    public function test_before_moves_the_pregnancy_and_takes_her_out_of_the_rate(): void
    {
        $this->close($this->closing([[0, 5], [1, 5], [2, 3], [3, null]], [0 => 'BEFORE', 1 => 'IN_SERVICE']))->assertSuccessful();

        // One came pregnant: 2 of 3 in their service, not 3 of 4.
        $this->assertEqualsWithDelta(66.67, (float) ServiceOrder::find($this->second)->final_pregnancy_rate, 0.01);
        $this->assertSame('PREGNANT_BEFORE_SERVICE', $this->femaleRow($this->second, $this->ids[0])->not_diagnosed_reason);
        $this->assertSame('PREGNANT', $this->femaleRow($this->second, $this->ids[1])->reproductive_status);
        $this->assertSame('PREGNANT', $this->femaleRow($this->first, $this->ids[0])->reproductive_status);
        $this->assertSame('CHECKED_IN_OTHER_ORDER', $this->femaleRow($this->first, $this->ids[1])->not_diagnosed_reason);
        $this->assertSame([$this->first, $this->second], [$this->gestationOf($this->ids[0])->service_order_id, $this->gestationOf($this->ids[1])->service_order_id]);
        $this->assertCount(3, $this->siresOf($this->ids[0]));
        foreach ([$this->first, $this->second] as $orderId) {
            $this->assertTrue(ServiceOrderHistory::where('service_order_id', $orderId)->where('action_reason', 'like', 'Se preñaron%')->exists());
            // Moving her pregnancy writes a second verdict the same day: still one female, and no re-check.
            $rounds = $this->apiAs('GET', "/service-orders/{$orderId}/diagnosis")->assertOk()->json('rounds');
            $this->assertCount(1, $rounds);
            $this->assertSame([4, 0], [$rounds[0]['diagnosed'], $rounds[0]['rechecks']]);
        }
    }

    public function test_an_earlier_order_already_closed_gets_its_result_updated(): void
    {
        // The cows' order closes first, one pregnant and one empty; the heifers without diagnosis.
        $this->apiAs('POST', "/service-orders/{$this->first}/close-service", ['withdrawal_date' => $this->day(-60)])->assertSuccessful();
        $cows = $this->femaleIds($this->cows);
        $this->apiAs('POST', "/service-orders/{$this->first}/close-diagnosis", [
            'closing_date' => $this->day(-1),
            'diagnoses' => [['caravan_id' => $cows[0], 'is_pregnant' => true, 'gestation_months' => 4], ['caravan_id' => $cows[1], 'is_pregnant' => false]],
            'not_diagnosed' => array_map(static fn (int $id): array => ['female_caravan_id' => $id, 'reason' => 'NOT_GATHERED'], $this->ids),
        ])->assertSuccessful();
        $this->assertEqualsWithDelta(50.0, (float) ServiceOrder::find($this->first)->final_pregnancy_rate, 0.01);

        $this->close($this->closing([[0, 5], [1, 3], [2, 3], [3, null]], [0 => 'BEFORE']))->assertSuccessful();

        // She was left there without planning it: told apart, the rate of the cows chosen for it stays.
        $this->assertEqualsWithDelta(50.0, (float) ServiceOrder::find($this->first)->final_pregnancy_rate, 0.01);
        $this->assertSame('PREGNANT', $this->femaleRow($this->first, $this->ids[0])->reproductive_status);
        $this->assertSame(1, $this->apiAs('GET', "/service-orders/{$this->first}/diagnosis")->assertOk()->json('summary.unplanned.pregnant'));
        $this->assertSame('SUCCESS', $this->statusOf($this->first));
    }

    public function test_without_months_or_with_months_of_the_service_nothing_is_asked(): void
    {
        $close = $this->closing([[0, 3], [1, 4], [2, 0], [3, null]]);

        $this->assertSame([], $this->apiAs('POST', "/service-orders/{$this->second}/closing-preview", $close)->assertOk()->json('data.conception_questions'));
        $this->close($close)->assertSuccessful();
    }

    public function test_the_ai_closing_asks_when_they_got_pregnant_and_records_the_answer(): void
    {
        $this->tacto($this->second, $this->ids[0], 5)->assertSuccessful();
        $said = ['empties' => array_map(fn (int $i): string => $this->tagOf($this->ids[$i]), [1, 2, 3]), 'closing_date' => $this->day(0)];
        $url = "/service-orders/{$this->second}/ai-close";

        $checked = $this->apiAs('POST', $url, $said + ['dry_run' => true])->assertOk();
        $this->assertSame([false, ['CONCEPTION', 'BREEDING_STEP']], [$checked->json('data.ready'), $checked->json('data.missing')]);
        $this->assertSame([$this->ids[0]], array_column($checked->json('data.conception_questions.0.females'), 'caravan_id'));
        $this->apiAs('POST', $url, $said)->assertStatus(422)->assertSee('se pre\u00f1aron', false);
        $this->assertSame('BULLS_WITHDRAWN', $this->statusOf($this->second));

        $answered = $said + ['conception_origins' => [['female_caravan_id' => $this->ids[0], 'origin' => 'BEFORE']]];
        $this->apiAs('POST', $url, $answered + ['dry_run' => true])->assertOk()->assertJsonPath('data.missing', ['BREEDING_STEP']);
        $answered += ['breeding_steps' => [['batch_id' => $this->heifers->id, 'answer' => 'LATER']]];
        $this->assertTrue($this->apiAs('POST', $url, $answered + ['dry_run' => true])->assertOk()->json('data.ready'));
        $this->apiAs('POST', $url, $answered)->assertStatus(201)->assertJsonPath('data.closed', true)->assertJsonPath('data.after.in_other_order', 1);
        $this->assertSame(1, $this->apiAs('GET', "/service-orders/{$this->second}/diagnosis")->assertOk()->json('by_batch.0.in_other_order'));
        $this->assertSame('PREGNANT_BEFORE_SERVICE', $this->femaleRow($this->second, $this->ids[0])->not_diagnosed_reason);
    }

    private function tagOf(int $femaleId): string
    {
        return (string) \App\Models\Caravan::findOrFail($femaleId)->identification;
    }

    /**
     * @param list<array{0: int, 1: float|int|null}> $verdicts heifer index and months (null: empty, 0: pregnant with no months)
     * @param array<int, string> $origins by heifer index
     * @return array<string, mixed>
     */
    private function closing(array $verdicts, array $origins = []): array
    {
        return [
            'closing_date' => $this->day(0),
            'diagnoses' => array_map(fn (array $v): array => ['caravan_id' => $this->ids[$v[0]], 'is_pregnant' => $v[1] !== null] + ($v[1] ? ['gestation_months' => $v[1]] : []), $verdicts),
            'conception_origins' => array_map(fn (int $i, string $origin): array => ['female_caravan_id' => $this->ids[$i], 'origin' => $origin], array_keys($origins), $origins),
            // Asked because the heifers are in Recría; what it does is in CloseWithBreedingStepTest.
            'breeding_steps' => [['batch_id' => $this->heifers->id, 'answer' => 'LATER']],
        ];
    }

    /** @param array<string, mixed> $payload */
    private function close(array $payload): TestResponse
    {
        return $this->apiAs('POST', "/service-orders/{$this->second}/close-diagnosis", $payload);
    }

    private function tacto(int $orderId, int $femaleId, ?float $months): TestResponse
    {
        return $this->apiAs('POST', "/caravans/{$femaleId}/gestation-diagnosis", [
            'service_order_id' => $orderId, 'is_pregnant' => $months !== null, 'gestation_months' => $months, 'diagnosis_date' => $this->day(0),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function detail(int $orderId): array
    {
        return collect($this->apiAs('GET', "/service-orders/{$orderId}/diagnosis")->assertOk()->json('females'))->keyBy('female_caravan_id')->all();
    }

    private function gestationOf(int $femaleId): CaravanGestation
    {
        return CaravanGestation::where('caravan_id', $femaleId)->where('is_current', true)->sole();
    }

    /** @return array<int, bool> */
    private function siresOf(int $femaleId): array
    {
        return DB::table('gestation_sires')->where('gestation_id', $this->gestationOf($femaleId)->id)->pluck('is_confirmed', 'sire_id')->map(static fn ($v): bool => (bool) $v)->all();
    }
}
