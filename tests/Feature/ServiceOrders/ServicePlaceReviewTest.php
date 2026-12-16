<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanLineage;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderIncident;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * Etapa 2.5 (Potreros, Fase 2): the place review when the bulls go out (P12) and the plan
 * differences of a planned order (P8). Every way out of each group, carried out in one transaction.
 */
class ServicePlaceReviewTest extends VeterinaryTestCase
{
    private const START = '2026-12-05';

    private Batch $cows;
    private Batch $neighbours;
    private Batch $fattening;
    private Batch $empties;
    private Batch $torada;
    private Paddock $south;
    private Paddock $north;
    private Caravan $immature;
    private int $cria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cria = (int) Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría'])->id;
        $invernada = (int) Activity::updateOrCreate(['code' => 'INVERNADA'], ['name' => 'Invernada'])->id;
        $this->cows = $this->batch('Vientres 1', $this->cria);
        $this->neighbours = $this->batch('Vientres 2', $this->cria);
        $this->fattening = $this->batch('Vaquillonas de Invernada', $invernada);
        $this->empties = $this->batch('Vacías', $this->cria);
        $this->torada = $this->batch('Torada', $this->cria);
        $this->south = $this->paddock('Potrero Sur');
        $this->north = $this->paddock('Potrero Norte');

        $this->stay($this->cows, $this->south);
        $this->stay($this->neighbours, $this->south);
        $this->stay($this->empties, $this->north);
        foreach (['V-001', 'V-002', 'V-003'] as $tag) {
            $this->female($tag, $this->cows);
        }
        $this->immature = $this->female('Q-031', $this->cows);
        $this->immature->update(['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'IMMATURE']);
        $this->female('W-001', $this->neighbours);
        $this->female('W-002', $this->neighbours);
    }

    public function test_the_review_lists_every_group_of_the_place(): void
    {
        $this->stay($this->fattening, $this->south);
        $this->female('R-001', $this->fattening);

        $review = $this->apiAs('GET', '/service-orders/start-review?' . http_build_query([
            'batch_id' => $this->cows->id,
            'start_date' => self::START,
            'male_caravan_ids' => [$this->bull('ANTHONY-TORO-TEST-004')->id],
        ]))->assertOk();

        $this->assertSame(['id' => $this->south->id, 'name' => 'Potrero Sur'], $review->json('place.paddock'));
        $groups = collect($review->json('place.groups'))->keyBy('key');
        $this->assertSame(['SET_ASIDE', 'ACCEPT'], $groups["unfit:{$this->cows->id}"]['options']);
        $this->assertSame('Q-031', $groups["unfit:{$this->cows->id}"]['caravans'][0]['tag']);
        // Nothing is suggested for another batch: only the user knows what it is doing there.
        $this->assertSame(['INCLUDE', 'MOVE', 'ACCEPT'], $groups["batch:{$this->neighbours->id}"]['options']);
        $this->assertNull($groups["batch:{$this->neighbours->id}"]['default']);
        $this->assertSame(['MOVE', 'ACCEPT'], $groups["batch:{$this->fattening->id}"]['options']);
        $this->assertStringContainsString('es de Invernada', $groups["batch:{$this->fattening->id}"]['note']);
        $this->assertTrue($review->json('can_start'));
    }

    public function test_the_start_waits_for_every_group_and_then_carries_them_out_together(): void
    {
        $this->stay($this->fattening, $this->south);
        $this->female('R-001', $this->fattening);
        $bull = $this->bull('ANTHONY-TORO-TEST-004');

        $refused = $this->start([$bull->id])->assertStatus(422);
        $this->assertEqualsCanonicalizing(
            ["place_decisions.unfit:{$this->cows->id}", "place_decisions.batch:{$this->neighbours->id}", "place_decisions.batch:{$this->fattening->id}"],
            array_keys($refused->json('errors'))
        );

        $orderId = (int) $this->start([$bull->id], [
            ['group' => "unfit:{$this->cows->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $this->empties->id],
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE'],
            ['group' => "batch:{$this->fattening->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->north->id],
        ])->assertStatus(201)->json('id');

        $this->assertEqualsCanonicalizing([$this->cows->id, $this->neighbours->id], ServiceOrderBatch::where('service_order_id', $orderId)->pluck('batch_id')->all());
        $this->assertSame(5, ServiceOrderFemale::where('service_order_id', $orderId)->count());
        $this->assertSame($this->empties->id, (int) $this->immature->fresh()->batch_id);
        $this->assertFalse(ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $this->immature->id)->exists());
        $this->assertSame($this->north->id, (int) BatchPaddockStay::where('batch_id', $this->fattening->id)->whereNull('left_on')->value('paddock_id'));
    }

    public function test_the_new_order_sheet_started_today_answers_the_place_of_each_lot(): void
    {
        $bull = $this->bull('ANTHONY-TORO-TEST-004');
        $issue = fn (array $lot) => $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => self::START,
            'lots' => [array_merge(['batch_id' => $this->cows->id, 'male_caravan_ids' => [$bull->id]], $lot)],
        ]);

        // Without answers the sheet is refused on its lot, one error per group.
        $refused = $issue([])->assertStatus(422);
        $this->assertContains("lots.0.place_decisions.batch:{$this->neighbours->id}", array_keys($refused->json('errors')));

        $orderId = (int) $issue([
            'place_decisions' => [
                ['group' => "unfit:{$this->cows->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $this->empties->id],
                ['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE'],
            ],
        ])->assertSuccessful()->json('orders.0.id');

        $this->assertEqualsCanonicalizing([$this->cows->id, $this->neighbours->id], ServiceOrderBatch::where('service_order_id', $orderId)->pluck('batch_id')->all());
        $this->assertSame($this->empties->id, (int) $this->immature->fresh()->batch_id);
    }

    public function test_the_new_order_sheet_can_start_in_a_place_not_registered(): void
    {
        $orderId = (int) $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => self::START,
            'lots' => [[
                'batch_id' => $this->cows->id,
                'male_caravan_ids' => [$this->bull('ANTHONY-TORO-TEST-004')->id],
                'unregistered_place' => true,
                'place_decisions' => [['group' => "unfit:{$this->cows->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $this->empties->id]],
            ]],
        ])->assertSuccessful()->json('orders.0.id');

        // Nobody else is reviewed there, and the order has no paddock.
        $this->assertSame([$this->cows->id], ServiceOrderBatch::where('service_order_id', $orderId)->pluck('batch_id')->all());
        $this->assertNull(\App\Models\ServiceOrderLocation::where('service_order_id', $orderId)->value('paddock_id'));
    }

    public function test_females_cannot_be_set_aside_into_a_batch_that_stays_with_the_bulls(): void
    {
        $this->stay($this->empties, $this->south, close: true);
        $bull = $this->bull('ANTHONY-TORO-TEST-004');

        $refused = $this->start([$bull->id], [
            ['group' => "unfit:{$this->cows->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $this->empties->id],
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE'],
        ])->assertStatus(422);

        $this->assertStringContainsString('Vacías está en Potrero Sur', $refused->json('errors')["place_decisions.unfit:{$this->cows->id}"][0]);
        $this->assertSame($this->cows->id, (int) $this->immature->fresh()->batch_id);
    }

    public function test_females_cannot_be_set_aside_into_the_death_batch(): void
    {
        $deathType = BatchType::firstOrCreate(['code' => 'INTERNAL_DEATH'], ['name' => 'Muertes', 'is_active' => true]);
        $deaths = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote de Muertes', 'is_active' => true, 'batch_type_id' => $deathType->id]);
        $bull = $this->bull('ANTHONY-TORO-TEST-004');

        $refused = $this->start([$bull->id], [
            ['group' => "unfit:{$this->cows->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $deaths->id],
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE'],
        ])->assertStatus(422);

        $this->assertStringContainsString('Registrar muerte', $refused->json('message'));
        $this->assertSame($this->cows->id, (int) $this->immature->fresh()->batch_id);
        $this->assertSame(0, ServiceOrder::count());
    }

    public function test_a_fattening_batch_left_with_the_bulls_is_kept_in_the_order_as_unplanned(): void
    {
        $this->stay($this->fattening, $this->south);
        $heifer = $this->female('R-001', $this->fattening);
        $bull = $this->bull('ANTHONY-TORO-TEST-004');

        $orderId = (int) $this->start([$bull->id], [
            ['group' => "unfit:{$this->cows->id}", 'action' => 'ACCEPT'],
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->north->id],
            ['group' => "batch:{$this->fattening->id}", 'action' => 'ACCEPT', 'reason' => 'Se separan el lunes'],
        ])->assertStatus(201)->json('id');

        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->fattening->id)->exists());
        $this->assertSame($this->fattening->id, (int) ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $heifer->id)->value('exposed_batch_id'));
        $this->assertTrue(ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $this->immature->id)->exists());
        $this->assertSame('UNPLANNED', ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->fattening->id)->value('entry_kind'));
        // The order already says the batch was not planned: only the unfit female of the chosen one is noted.
        $note = ServiceOrderIncident::where('service_order_id', $orderId)->where('type', 'UNWANTED_EXPOSURE')->sole();
        $this->assertStringContainsString('Q-031', $note->detail);
        $this->assertFalse(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->neighbours->id)->exists());
    }

    public function test_calves_with_no_mother_on_record_are_asked_about_and_reach_the_tacto_when_accepted(): void
    {
        $calves = AnimalCategory::updateOrCreate(['code' => 'TERNERO'], ['name' => 'Ternero', 'sex' => 'BOTH', 'is_reproductive' => false]);
        $this->stay($this->fattening, $this->south);
        $calf = $this->female('R-100', $this->fattening);
        $atFoot = $this->female('R-101', $this->cows);
        foreach ([$calf, $atFoot] as $young) {
            $young->update(['category_id' => $calves->id, 'teeth' => 0]);
        }
        $mother = Caravan::where('identification', 'V-001')->firstOrFail();
        CaravanLineage::create(['caravan_id' => $atFoot->id, 'mother_id' => $mother->id, 'birth_date' => '2026-09-01', 'is_nursing' => true]);
        $bull = $this->bull('ANTHONY-TORO-TEST-004');
        $decisions = [
            ['group' => "unfit:{$this->cows->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $this->empties->id],
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->north->id],
        ];

        $refused = $this->start([$bull->id], $decisions)->assertStatus(422);
        $this->assertSame(["place_decisions.batch:{$this->fattening->id}"], array_keys($refused->json('errors')));

        $orderId = (int) $this->start([$bull->id], [...$decisions, ['group' => "batch:{$this->fattening->id}", 'action' => 'ACCEPT']])
            ->assertStatus(201)->json('id');

        $exposed = ServiceOrderFemale::where('service_order_id', $orderId)->pluck('female_caravan_id');
        $this->assertContains($calf->id, $exposed);
        $this->assertNotContains($atFoot->id, $exposed);
        $this->assertSame(0, ServiceOrderIncident::where('service_order_id', $orderId)->count());

        $this->apiAs('POST', "/caravans/{$calf->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'diagnosis_date' => now()->toDateString(),
        ])->assertSuccessful();
        $this->assertSame('PREGNANT', ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $calf->id)->value('reproductive_status'));
    }

    public function test_a_fertile_male_in_the_paddock_stops_the_start_with_no_option(): void
    {
        $this->stay($this->torada, $this->south);
        $this->bull('ANTHONY-TORO-TEST-005');
        $bull = $this->bull('ANTHONY-TORO-TEST-004');

        $review = $this->apiAs('GET', '/service-orders/start-review?' . http_build_query([
            'batch_id' => $this->cows->id,
            'start_date' => self::START,
            'male_caravan_ids' => [$bull->id],
        ]))->assertOk();
        $this->assertFalse($review->json('can_start'));
        $this->assertSame("males:{$this->torada->id}", collect($review->json('blockers'))->firstWhere('code', 'PLACE')['group']);

        $refused = $this->start([$bull->id], [
            ['group' => "unfit:{$this->cows->id}", 'action' => 'ACCEPT'],
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE'],
        ])->assertStatus(422);
        $this->assertStringContainsString('ANTHONY-TORO-TEST-005', $refused->json('errors')["place_decisions.males:{$this->torada->id}"][0]);
    }

    public function test_nothing_set_aside_stays_moved_when_the_start_fails_afterwards(): void
    {
        $this->start([999999], [
            ['group' => "unfit:{$this->cows->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $this->empties->id],
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->north->id],
        ])->assertStatus(422);

        $this->assertSame($this->cows->id, (int) $this->immature->fresh()->batch_id);
        $this->assertSame($this->south->id, (int) BatchPaddockStay::where('batch_id', $this->neighbours->id)->whereNull('left_on')->value('paddock_id'));
    }

    public function test_a_planned_order_shows_what_changed_and_starts_in_the_planned_paddock(): void
    {
        $bull = $this->bull('ANTHONY-TORO-TEST-004');
        $this->immature->update(['is_breeding_eligible' => true, 'breeding_exclusion_reason' => null]);
        $orderId = (int) $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => now()->addDays(10)->toDateString(),
            'lots' => [[
                'batch_id' => $this->neighbours->id,
                'male_caravan_ids' => [$bull->id],
                'paddock_id' => $this->north->id,
            ]],
        ])->assertSuccessful()->json('orders.0.id');
        $this->assertSame($this->north->id, (int) ServiceOrder::whereKey($orderId)->value('planned_paddock_id'));

        // Since it was planned one cow left: the batch is in the South and has one head less.
        Caravan::where('identification', 'W-002')->update(['batch_id' => $this->cows->id]);

        $review = $this->apiAs('GET', '/service-orders/start-review?' . http_build_query([
            'service_order_id' => $orderId,
            'start_date' => self::START,
        ]))->assertOk();
        $differences = collect($review->json('plan_differences'))->keyBy('code');
        $this->assertSame(['id' => $this->north->id, 'name' => 'Potrero Norte'], $differences['PADDOCK']['planned']);
        $this->assertSame(['id' => $this->south->id, 'name' => 'Potrero Sur'], $differences['PADDOCK']['today']);
        $this->assertSame(['planned' => 2, 'today' => 1], ['planned' => $differences['HEADS']['planned'], 'today' => $differences['HEADS']['today']]);
        // Reviewed where it was planned: the North holds nobody else.
        $this->assertSame(['id' => $this->north->id, 'name' => 'Potrero Norte'], $review->json('place.paddock'));

        $this->apiAs('POST', "/service-orders/{$orderId}/start", [
            'start_date' => self::START,
            'place_decisions' => [['group' => "batch:{$this->empties->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->south->id]],
        ])->assertOk();

        $this->assertSame($this->north->id, (int) BatchPaddockStay::where('batch_id', $this->neighbours->id)->whereNull('left_on')->value('paddock_id'));
        $this->assertSame('APPROVED', ServiceOrder::whereKey($orderId)->value('status'));
    }

    /**
     * @param int[] $bullIds
     * @param list<array<string, mixed>>|null $decisions
     */
    private function start(array $bullIds, ?array $decisions = null)
    {
        return $this->apiAs('POST', "/batches/{$this->cows->id}/start-service", array_filter([
            'male_caravan_ids' => $bullIds,
            'planned_start_date' => self::START,
            'service_type' => 'single',
            'place_decisions' => $decisions,
        ], static fn ($value) => $value !== null));
    }

    private function batch(string $name, int $activityId): Batch
    {
        return Batch::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'activity_id' => $activityId]);
    }

    private function paddock(string $name): Paddock
    {
        return Paddock::create(['company_id' => $this->company->id, 'name' => $name, 'kind' => 'PASTURE', 'area_ha' => 80, 'is_active' => true]);
    }

    private function stay(Batch $batch, Paddock $paddock, bool $close = false): void
    {
        if ($close) {
            BatchPaddockStay::where('batch_id', $batch->id)->whereNull('left_on')->update(['left_on' => '2026-11-01', 'exit_source' => 'MANUAL']);
        }
        BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'paddock_id' => $paddock->id, 'entered_on' => '2026-11-01', 'source' => 'MANUAL']);
    }

    private function female(string $tag, Batch $batch): Caravan
    {
        return Caravan::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'identification' => $tag, 'sex' => 'H', 'teeth' => 4]);
    }

    private function bull(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', $tag)->firstOrFail();
        $bull->update(['batch_id' => $this->torada->id]);

        return $bull;
    }
}
