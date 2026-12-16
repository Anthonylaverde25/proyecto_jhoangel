<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderIncident;

/**
 * One review for every way females and bulls end up together: nothing comes answered, every path
 * refuses without an answer, and each answer leaves what it says.
 */
class ServiceVerificationTest extends ServiceFieldTestCase
{
    private Paddock $north;
    private Paddock $east;
    private Batch $cows;
    private Batch $heifers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = $this->paddock('Norte');
        $this->east = $this->paddock('Este');
        $this->cows = $this->batch('Vientres', $this->cria, $this->north, 3);
        $this->heifers = $this->batch('Vaquillonas 1', $this->recria, $this->north, 4);
    }

    public function test_nothing_comes_answered_and_the_review_tells_what_each_answer_does(): void
    {
        $steers = $this->batch('Novillos 3', $this->invernada, $this->north);
        $steer = \App\Models\AnimalCategory::updateOrCreate(['code' => 'NOVILLO'], ['name' => 'Novillo', 'sex' => 'M', 'is_reproductive' => false]);
        $this->female($steers, 'NOV-1')->update(['sex' => 'M', 'category_id' => $steer->id]);

        $open = $this->review()->json('place');
        $question = collect($open['groups'])->firstWhere('key', "batch:{$this->heifers->id}");
        $this->assertSame('Vaquillonas 1 · Recría · 4 vacías', $question['message']);
        $this->assertSame(['INCLUDE', 'MOVE', 'ACCEPT'], $question['options']);
        $this->assertNull($question['default']);
        $this->assertNull($question['answer']);
        $this->assertSame(["batch:{$this->heifers->id}"], array_keys($open['missing']));
        $this->assertSame(['Novillos 3 también está en Norte: no tiene hembras.'], $open['notices']);
        $this->assertSame(['bulls' => 1, 'females' => 3], $open['exposure']);

        $day = now()->subDays(30)->format('d/m');
        $entering = $this->review($this->answer("batch:{$this->heifers->id}", 'INCLUDE'))->json('place');
        $this->assertSame([], $entering['missing']);
        $this->assertSame(["Vientres y Vaquillonas 1 entran al servicio desde el {$day}."], $entering['outcome']);
        $this->assertSame(7, $entering['exposure']['females']);

        $left = $this->review($this->answer("batch:{$this->heifers->id}", 'ACCEPT'))->json('place');
        $this->assertSame([
            "Vientres entra al servicio desde el {$day}.",
            'Vaquillonas 1 queda con los toros, sin planificar: sus 4 hembras se revisan en el tacto.',
        ], $left['outcome']);

        $noPaddock = $this->review($this->answer("batch:{$this->heifers->id}", 'MOVE'))->json('place');
        $this->assertSame('Elegí a qué potrero va Vaquillonas 1.', $noPaddock['missing']["batch:{$this->heifers->id}"]);

        $moved = $this->review($this->answer("batch:{$this->heifers->id}", 'MOVE', ['destination_paddock_id' => $this->east->id]))->json('place');
        $this->assertSame("Vaquillonas 1 pasa a Este el {$day}.", $moved['outcome'][1]);
        $this->assertSame(3, $moved['exposure']['females']);
    }

    public function test_every_batch_chosen_by_the_user_leaves_nothing_to_ask(): void
    {
        $review = $this->review([], ['served_batch_ids' => [$this->heifers->id]])->json('place');

        $this->assertSame([], $review['missing']);
        $this->assertSame([], array_filter($review['groups'], static fn (array $g): bool => $g['severity'] === 'DECIDE'));
    }

    public function test_the_start_is_refused_without_an_answer_and_each_answer_leaves_what_it_says(): void
    {
        $this->start($this->cows)->assertStatus(422)->assertJsonValidationErrors("place_decisions.batch:{$this->heifers->id}");
        $this->assertSame(0, ServiceOrder::count());

        $orderId = (int) $this->start($this->cows, decisions: $this->answer("batch:{$this->heifers->id}", 'ACCEPT'))->assertStatus(201)->json('id');

        $this->assertSame('UNPLANNED', $this->kind($orderId, $this->heifers));
        $this->assertSame(['CHOSEN' => 3, 'UNPLANNED' => 4], $this->femalesByKind($orderId));
        $this->assertSame(0, ServiceOrderIncident::count());
    }

    public function test_a_chosen_batch_needs_someone_to_serve_unless_it_still_waits_for_its_animals(): void
    {
        $this->moveAway($this->heifers);
        $pregnant = $this->batch('Preñadas', $this->cria, $this->north, 1);
        \App\Models\CaravanGestation::create(['caravan_id' => $this->femaleIds($pregnant)[0], 'company_id' => $this->company->id, 'status' => 'PREGNANT', 'is_current' => true, 'diagnosis_date' => $this->day(-40), 'estimated_months' => 4]);
        $empty = $this->batch('Lote vacío', $this->recria, $this->north);

        $this->assertSame(['NO_FEMALES'], array_column($this->review([], ['served_batch_ids' => [$pregnant->id]])->json('blockers'), 'code'));
        $this->start($this->cows, extra: ['served_batch_ids' => [$pregnant->id]])->assertStatus(422);

        $orderId = (int) $this->start($this->cows, extra: ['served_batch_ids' => [$empty->id]])->assertStatus(201)->json('id');
        $this->assertSame('CHOSEN', $this->kind($orderId, $empty));
    }

    public function test_moving_a_batch_out_to_other_bulls_asks_again_for_that_paddock(): void
    {
        $others = $this->batch('Vacas 2', $this->cria, $this->east, 2);
        $eastId = (int) $this->start($others, [self::BULL_2])->assertStatus(201)->json('id');
        $out = $this->answer("batch:{$this->heifers->id}", 'MOVE', ['destination_paddock_id' => $this->east->id]);

        $review = $this->review($out)->json('place');
        $entry = collect($review['groups'])->firstWhere('key', "entry:{$this->heifers->id}");
        $this->assertStringContainsString("En Este están los toros de {$this->code($eastId)}", $entry['message']);
        $this->assertSame(['INCLUDE', 'ACCEPT'], $entry['options']);
        $this->assertSame(["entry:{$this->heifers->id}"], array_keys($review['missing']));
        $this->start($this->cows, decisions: $out)->assertStatus(422)->assertJsonValidationErrors("place_decisions.entry:{$this->heifers->id}");

        $answered = [...$out, ...$this->answer("entry:{$this->heifers->id}", 'ACCEPT')];
        $this->assertStringEndsWith("y queda con los toros de {$this->code($eastId)}, sin planificar.", $this->review($answered)->json('place.outcome.1'));
        $orderId = (int) $this->start($this->cows, decisions: $answered)->assertStatus(201)->json('id');

        $this->assertNull($this->row($orderId, $this->heifers));
        $this->assertSame('UNPLANNED', $this->kind($eastId, $this->heifers));
    }

    public function test_a_batch_that_arrives_is_chosen_or_unplanned_as_the_user_says(): void
    {
        $this->moveAway($this->heifers);
        $orderId = (int) $this->start($this->cows)->assertStatus(201)->json('id');

        $this->move($this->heifers, $this->north)->assertStatus(422)->assertJsonValidationErrors("place_decisions.batch:{$this->heifers->id}");
        $this->assertSame($this->east->id, $this->paddockOf($this->heifers));

        $this->move($this->heifers, $this->north, decisions: $this->answer("batch:{$this->heifers->id}", 'ACCEPT'))->assertOk();
        $this->assertSame('UNPLANNED', $this->kind($orderId, $this->heifers));
        $this->assertSame(['CHOSEN' => 3, 'UNPLANNED' => 4], $this->femalesByKind($orderId));
        $this->assertSame(0, ServiceOrderIncident::count());

        // Entry and exit already happened: exposed only between those days.
        $this->move($this->heifers, $this->east, day: -7)->assertOk();
        $row = $this->row($orderId, $this->heifers);
        $this->assertSame([$this->day(-10), $this->day(-7)], [$row->served_from->toDateString(), $row->served_until->toDateString()]);

        // It comes back, this time to be served.
        $this->move($this->heifers, $this->north, day: -5, decisions: $this->answer("batch:{$this->heifers->id}", 'INCLUDE'))->assertOk();
        $this->assertSame('CHOSEN', $this->kind($orderId, $this->heifers));
        $this->assertSame(['CHOSEN' => 7], $this->femalesByKind($orderId));
    }

    public function test_steers_and_pregnant_cows_are_never_asked_about_and_stay_out_of_the_order(): void
    {
        $this->moveAway($this->heifers);
        $orderId = (int) $this->start($this->cows)->assertStatus(201)->json('id');
        $pregnant = $this->batch('Preñadas', $this->cria, $this->east, 2);
        foreach ($this->femaleIds($pregnant) as $id) {
            \App\Models\CaravanGestation::create(['caravan_id' => $id, 'company_id' => $this->company->id, 'status' => 'PREGNANT', 'is_current' => true, 'diagnosis_date' => $this->day(-40), 'estimated_months' => 4]);
        }

        $this->move($pregnant, $this->north)->assertOk();

        $this->assertNull($this->row($orderId, $pregnant));
        $this->assertSame(3, array_sum($this->femalesByKind($orderId)));
    }

    public function test_an_empty_batch_is_asked_about_because_it_will_hold_females(): void
    {
        $this->moveAway($this->heifers);
        $orderId = (int) $this->start($this->cows)->assertStatus(201)->json('id');
        $empty = $this->batch('Lote vacío', $this->recria, $this->east);

        $this->move($empty, $this->north)->assertStatus(422);
        $this->move($empty, $this->north, decisions: $this->answer("batch:{$empty->id}", 'ACCEPT'))->assertOk();

        $this->assertSame('UNPLANNED', $this->kind($orderId, $empty));
    }

    public function test_a_batch_created_where_the_bulls_are_answers_under_its_own_name(): void
    {
        $this->moveAway($this->heifers);
        $orderId = (int) $this->start($this->cows)->assertStatus(201)->json('id');
        $create = fn (array $decisions) => $this->apiAs('POST', '/batches', [
            'name' => 'Lote nuevo', 'activity_id' => $this->recria, 'is_confined' => false,
            'batch_type_id' => (int) \App\Models\BatchType::where('code', 'OPERATIONAL')->value('id'),
            'paddock_id' => $this->north->id, 'paddock_date' => $this->day(-5), 'place_decisions' => $decisions,
        ]);

        $create([])->assertStatus(422)->assertJsonValidationErrors('place_decisions.batch:new');
        $this->assertFalse(Batch::where('name', 'Lote nuevo')->exists());

        $id = (int) $create([['group' => 'batch:new', 'action' => 'ACCEPT']])->assertCreated()->json('id');
        $this->assertSame('UNPLANNED', $this->kind($orderId, Batch::findOrFail($id)));
    }

    public function test_females_that_leave_a_shared_paddock_to_other_bulls_are_asked_about(): void
    {
        $this->moveAway($this->heifers);
        $orderId = (int) $this->start($this->cows)->assertStatus(201)->json('id');
        $second = $this->batch('Vacas 2', $this->cria, $this->east, 2);
        $this->moveAway($this->heifers, $this->paddock('Oeste'));
        $secondId = (int) $this->start($second, [self::BULL_2])->assertStatus(201)->json('id');
        $south = $this->paddock('Sur');
        $third = $this->batch('Vacas 3', $this->cria, $south, 2);
        $thirdId = (int) $this->start($third, [self::BULL_3])->assertStatus(201)->json('id');
        $this->move($second, $this->north, day: -12)->assertOk();

        $withdraw = fn (array $decisions) => $this->apiAs('POST', "/service-orders/{$orderId}/close-service", [
            'withdrawal_date' => $this->day(-5),
            'default_destination_batch_id' => $this->torada->id,
            'females_after_service' => 'MOVE_OUT',
            'females_paddock_id' => $south->id,
            'place_decisions' => $decisions,
        ]);
        $preview = $this->apiAs('GET', "/service-orders/{$orderId}/juntada?" . http_build_query(['paddock_id' => $south->id, 'date' => $this->day(-5)]))->assertOk();
        $this->assertSame(["batch:{$this->cows->id}"], array_column($preview->json('place_review.groups'), 'key'));
        // They still owe their tacto to this order: they cannot be chosen for another one.
        $this->assertSame(['ACCEPT'], $preview->json('place_review.groups.0.options'));

        $withdraw([])->assertStatus(422);
        $this->assertSame($this->north->id, $this->paddockOf($this->cows));

        $withdraw($this->answer("batch:{$this->cows->id}", 'ACCEPT'))->assertOk();
        $this->assertSame($south->id, $this->paddockOf($this->cows));
        $this->assertSame('UNPLANNED', $this->kind($thirdId, $this->cows));
        $this->assertSame($this->north->id, $this->paddockOf($second));
        $this->assertNotSame(0, $secondId);
    }

    /** @param list<array<string, mixed>> $decisions @param array<string, mixed> $extra */
    private function review(array $decisions = [], array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->apiAs('POST', '/service-orders/start-review', $extra + [
            'batch_id' => $this->cows->id,
            'start_date' => $this->day(-30),
            'male_caravan_ids' => [$this->bull(self::BULL_1)->id],
            'place_decisions' => $decisions,
        ])->assertOk();
    }

    private function moveAway(Batch $batch, ?Paddock $to = null): void
    {
        BatchPaddockStay::where('batch_id', $batch->id)->delete();
        $this->stay($batch, $to ?? $this->east);
    }

    private function paddockOf(Batch $batch): int
    {
        return (int) BatchPaddockStay::where('batch_id', $batch->id)->whereNull('left_on')->value('paddock_id');
    }

    private function kind(int $orderId, Batch $batch): string
    {
        return (string) ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $batch->id)->orderByDesc('id')->toBase()->value('entry_kind');
    }
}
