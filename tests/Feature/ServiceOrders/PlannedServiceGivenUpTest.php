<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Batch;
use App\Models\Paddock;
use App\Models\ServiceOrderMale;

/**
 * A batch with a planned service that meets other bulls: the plan ends only when the batch enters
 * the other service, and the user says what happens with each of its bulls.
 */
class PlannedServiceGivenUpTest extends ServiceFieldTestCase
{
    private Paddock $north;
    private Paddock $east;
    private Batch $cows;
    private Batch $heifers;
    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = $this->paddock('Norte');
        $this->east = $this->paddock('Este');
        $this->cows = $this->batch('Vientres', $this->cria, $this->north, 3);
        $this->heifers = $this->batch('Vaquillonas 1', $this->recria, $this->east, 4);
        $this->orderId = (int) $this->start($this->cows)->assertStatus(201)->json('id');
    }

    public function test_entering_the_service_ends_the_plan_and_asks_about_its_bull(): void
    {
        $planId = $this->plan($this->heifers);
        $key = "plan_bull:{$planId}:{$this->bull(self::BULL_2)->id}";
        $enter = $this->answer("batch:{$this->heifers->id}", 'INCLUDE');

        $review = $this->preview($enter);
        $question = collect($review['groups'])->firstWhere('key', $key);
        $this->assertSame(['BULL_GOES', 'BULL_STAYS'], $question['options']);
        $this->assertNull($question['default']);
        $this->assertSame("El servicio planificado {$this->code($planId)} de Vaquillonas 1 se anula. ¿Qué hacemos con " . self::BULL_2 . ', su toro?', $question['message']);
        $this->assertSame([$key], array_keys($review['missing']));
        $this->move($this->heifers, $this->north, decisions: $enter)->assertStatus(422)->assertJsonValidationErrors("place_decisions.{$key}");
        $this->assertSame('PLANNED', $this->statusOf($planId));

        $answered = [...$enter, ...$this->answer($key, 'BULL_GOES')];
        $review = $this->preview($answered);
        $this->assertSame([], $review['missing']);
        $this->assertContains("El servicio planificado {$this->code($planId)} se anula. " . self::BULL_2 . ' va con el lote a Norte.', $review['outcome']);
        $this->assertSame(['bulls' => 2, 'females' => 7], $review['exposure']);

        $this->move($this->heifers, $this->north, decisions: $answered)->assertOk();
        $this->assertSame('CANCELLED', $this->statusOf($planId));
        $row = ServiceOrderMale::where('service_order_id', $this->orderId)->where('male_caravan_id', $this->bull(self::BULL_2)->id)->sole();
        $this->assertSame($this->day(-10), substr((string) $row->joined_at, 0, 10));
    }

    public function test_the_bull_that_stays_is_free_and_never_a_possible_sire(): void
    {
        $planId = $this->plan($this->heifers);
        $bullId = $this->bull(self::BULL_2)->id;

        $this->move($this->heifers, $this->north, decisions: [
            ...$this->answer("batch:{$this->heifers->id}", 'INCLUDE'),
            ...$this->answer("plan_bull:{$planId}:{$bullId}", 'BULL_STAYS'),
        ])->assertOk();

        $this->assertSame('CANCELLED', $this->statusOf($planId));
        $this->assertNotContains($bullId, $this->bullsOf($this->orderId));
        $other = $this->batch('Vacas 2', $this->cria, $this->paddock('Sur'), 2);
        $this->start($other, [self::BULL_2], day: -5)->assertStatus(201);
    }

    public function test_a_bull_that_cannot_enter_is_told_and_asks_nothing(): void
    {
        $planId = $this->plan($this->heifers);
        $other = $this->batch('Vacas 2', $this->cria, $this->paddock('Sur'), 2);
        $this->start($other, [self::BULL_2])->assertStatus(201);

        $review = $this->preview($this->answer("batch:{$this->heifers->id}", 'INCLUDE'));

        $this->assertSame([], $review['missing']);
        $notice = implode(' ', $review['notices']);
        $this->assertStringContainsString("El servicio planificado {$this->code($planId)} de Vaquillonas 1 se anula.", $notice);
        $this->assertStringContainsString('ya está en otro servicio en curso', $notice);
        $this->move($this->heifers, $this->north, decisions: $this->answer("batch:{$this->heifers->id}", 'INCLUDE'))->assertOk();
        $this->assertSame('CANCELLED', $this->statusOf($planId));
    }

    public function test_a_plan_with_other_batches_goes_on_for_them_and_keeps_its_bulls(): void
    {
        $more = $this->batch('Vaquillonas 2', $this->recria, $this->east, 2);
        $planId = $this->plan($this->heifers, others: [$more]);
        $enter = $this->answer("batch:{$this->heifers->id}", 'INCLUDE');

        $review = $this->preview($enter);
        $this->assertSame([], $review['missing']);
        $this->assertContains("Vaquillonas 1 sale del servicio planificado {$this->code($planId)}, que sigue para sus otros lotes.", $review['outcome']);

        $this->move($this->heifers, $this->north, decisions: $enter)->assertOk();
        $this->assertSame('PLANNED', $this->statusOf($planId));
        $this->assertNull($this->row($planId, $this->heifers));
        $this->assertNotNull($this->row($planId, $more));
    }

    public function test_left_without_planning_it_the_plan_stays_and_waits_for_the_batch_to_leave_those_bulls(): void
    {
        $planId = $this->plan($this->heifers);
        $review = $this->preview($this->answer("batch:{$this->heifers->id}", 'ACCEPT'));
        $this->assertStringNotContainsString('se anula', implode(' ', $review['outcome']));
        $this->move($this->heifers, $this->north, decisions: $this->answer("batch:{$this->heifers->id}", 'ACCEPT'))->assertOk();
        $this->assertSame('PLANNED', $this->statusOf($planId));

        $this->apiAs('POST', "/service-orders/{$planId}/start", ['start_date' => $this->day(-5)])
            ->assertStatus(422)
            ->assertJsonPath('message', "El lote 'Vaquillonas 1' está con los toros de {$this->code($this->orderId)}, sin planificar. Movelo a otro potrero antes de iniciar {$this->code($planId)}.");

        // Entry and exit recorded: the planned service starts on its day.
        $this->move($this->heifers, $this->east, day: -7)->assertOk();
        $this->apiAs('POST', "/service-orders/{$planId}/start", ['start_date' => $this->day(-5)])->assertSuccessful();
        $this->assertSame('APPROVED', $this->statusOf($planId));
    }

    public function test_starting_another_service_on_the_batch_tells_that_the_plan_ends(): void
    {
        $planId = $this->plan($this->heifers);

        $outcome = $this->apiAs('POST', '/service-orders/start-review', [
            'batch_id' => $this->heifers->id, 'service_method' => 'NATURAL', 'start_date' => $this->day(-5), 'male_caravan_ids' => [$this->bull(self::BULL_3)->id],
        ])->assertOk()->json('place.outcome');
        $this->assertContains("El servicio planificado {$this->code($planId)} se anula.", $outcome);

        $this->start($this->heifers, [self::BULL_3], day: -5)->assertStatus(201);
        $this->assertSame('CANCELLED', $this->statusOf($planId));
    }

    /** @param list<array<string, mixed>> $decisions @return array<string, mixed> */
    private function preview(array $decisions): array
    {
        $response = $this->apiAs('POST', "/batches/{$this->heifers->id}/paddock-move/preview", [
            'paddock_id' => $this->north->id, 'date' => $this->day(-10), 'place_decisions' => $decisions,
        ])->assertOk();

        return $response->json('place_review') ?? $response->json('data.place_review');
    }
}
