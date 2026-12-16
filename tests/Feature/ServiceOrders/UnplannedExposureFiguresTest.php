<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Core\ValueObjects\ServiceOrderDiagnosisSummary;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderHistory;

/**
 * The figures of a service that met females nobody chose for it: the batch sheet, the «En servicio»
 * count and the pregnancy rate tell them apart.
 */
class UnplannedExposureFiguresTest extends ServiceFieldTestCase
{
    private Paddock $north;
    private Batch $cows;
    private Batch $fattening;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = $this->paddock('Norte');
        $this->cows = $this->batch('Vientres', $this->cria, $this->north, 4);
        $this->fattening = $this->batch('Vaquillonas 5', $this->invernada, $this->north, 2);
    }

    public function test_the_rate_of_the_order_is_read_over_the_chosen_females(): void
    {
        $summary = ServiceOrderDiagnosisSummary::fromFemales([
            ...$this->verdicts(27, 'PREGNANT', 'CHOSEN'), ...$this->verdicts(3, 'EMPTY', 'CHOSEN'),
            ...$this->verdicts(5, 'EMPTY', 'UNPLANNED'),
        ]);

        $this->assertSame(90.0, $summary->pregnancyRate());
        $this->assertSame(['total' => 5, 'pregnant' => 0, 'empty' => 5, 'pending' => 0, 'other' => 0], $summary->getUnplanned());
        $this->assertSame([35, 27, 3], [$summary->getTotal(), $summary->getRatedPregnant(), $summary->getRatedEmpty()]);
    }

    public function test_an_order_nobody_was_chosen_for_keeps_its_rate(): void
    {
        $summary = ServiceOrderDiagnosisSummary::fromFemales([
            ...$this->verdicts(1, 'PREGNANT', 'UNPLANNED'), ...$this->verdicts(3, 'EMPTY', 'UNPLANNED'),
        ]);

        $this->assertSame(25.0, $summary->pregnancyRate());
        $this->assertNull($summary->getUnplanned());
    }

    public function test_every_female_needs_a_result_and_the_closing_keeps_the_rate_of_the_chosen_ones(): void
    {
        $orderId = $this->startWithFatteningLeft();
        $cows = $this->femaleIds($this->cows);
        $left = $this->femaleIds($this->fattening);
        $results = static fn (array $pregnant, array $empty): array => [
            ...array_map(static fn (int $id): array => ['caravan_id' => $id, 'is_pregnant' => true], $pregnant),
            ...array_map(static fn (int $id): array => ['caravan_id' => $id, 'is_pregnant' => false], $empty),
        ];
        $close = fn (array $diagnoses) => $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->toDateString(), 'diagnoses' => $diagnoses,
            'bull_action' => 'MOVE_NOW', 'bull_destination_batch_id' => $this->torada->id,
        ]);

        $close($results(array_slice($cows, 0, 3), [$cows[3]]))->assertStatus(422);
        $close($results(array_slice($cows, 0, 3), [$cows[3], ...$left]))->assertOk();

        $this->assertEqualsWithDelta(75.0, (float) ServiceOrder::find($orderId)->final_pregnancy_rate, 0.01);
        $diagnosis = $this->apiAs('GET', "/service-orders/{$orderId}/diagnosis")->assertOk();
        $this->assertSame(['total' => 2, 'pregnant' => 0, 'empty' => 2, 'pending' => 0, 'other' => 0], $diagnosis->json('summary.unplanned'));
        $this->assertSame([['CHOSEN', 4, 75], ['UNPLANNED', 2, 0]], collect($diagnosis->json('by_batch'))
            ->sortBy('entry_kind')->map(static fn (array $b): array => [$b['entry_kind'], $b['females'], $b['pregnancy_rate']])->values()->all());
        $this->assertTrue(ServiceOrderHistory::where('service_order_id', $orderId)
            ->where('action_reason', 'like', '%3 preñadas, 1 vacías (preñez 75,0_)%Exposición no planificada: 0 preñadas de 2%')->exists());
    }

    public function test_the_batches_tell_how_many_females_are_with_the_bulls_today(): void
    {
        $orderId = $this->startWithFatteningLeft();
        $this->female($this->cows, 'NOVILLITO-1')->update(['sex' => 'M']);

        $list = $this->apiAs('GET', '/batches')->assertOk()->json();
        $rows = collect($list['data'] ?? $list)->keyBy('id');

        $this->assertSame([4, 0], [$rows[$this->cows->id]['service_females_count'], $rows[$this->cows->id]['unplanned_females_count']]);
        $this->assertSame([0, 2], [$rows[$this->fattening->id]['service_females_count'], $rows[$this->fattening->id]['unplanned_females_count']]);
        $this->assertSame([0, 0], [$rows[$this->torada->id]['service_females_count'], $rows[$this->torada->id]['unplanned_females_count']]);
        $this->assertSame($this->code($orderId), $rows[$this->cows->id]['active_service_order']['code']);
    }

    public function test_the_batch_sheet_shows_reproduction_out_of_cria_when_there_is_something_to_tell(): void
    {
        $nothing = $this->batch('Recría General', $this->recria, null, 2);
        $pregnant = $this->batch('Recría Preñada', $this->recria, null, 2);
        CaravanGestation::create(['caravan_id' => $this->femaleIds($pregnant)[0], 'is_current' => true, 'start_date' => $this->day(-60)]);
        $chosen = $this->batch('Vaquillonas 1', $this->recria, $this->paddock('Sur'), 2);
        $this->start($chosen, [self::BULL_2], decisions: $this->answer("heifers:{$chosen->id}", 'DECIDE_LATER'))->assertSuccessful();
        $this->startWithFatteningLeft();

        $this->assertNull($this->overview($nothing)['reproductive']);
        $this->assertSame(1, $this->overview($pregnant)['reproductive']['pregnant']);
        $this->assertSame(2, $this->overview($chosen)['reproductive']['females']);
        $this->assertSame(2, $this->overview($this->fattening)['reproductive']['females']);

        $since = now()->addDays(-30)->format('d/m/Y');
        $this->assertSame("Servicio en curso desde {$since}", $this->serviceNotice($chosen));
        $this->assertSame("Con toros desde {$since}, sin planificar", $this->serviceNotice($this->fattening));
    }

    private function startWithFatteningLeft(): int
    {
        return (int) $this->start($this->cows, decisions: $this->answer("batch:{$this->fattening->id}", 'ACCEPT', ['reason' => 'Se separan el lunes']))
            ->assertSuccessful()->json('id');
    }

    /** @return array<string, mixed> */
    private function overview(Batch $batch): array
    {
        return $this->apiAs('GET', "/batches/{$batch->id}/overview")->assertOk()->json();
    }

    private function serviceNotice(Batch $batch): ?string
    {
        return collect($this->overview($batch)['alerts'])->firstWhere('type', 'ACTIVE_SERVICE')['message'] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function verdicts(int $count, string $status, string $kind): array
    {
        static $id = 0;

        return array_map(static function () use (&$id, $status, $kind): array {
            return ['female_caravan_id' => ++$id, 'exposed_until' => '2026-09-01', 'diagnosed_at' => '2026-12-01', 'reproductive_status' => $status, 'entry_kind' => $kind];
        }, range(1, $count));
    }
}
