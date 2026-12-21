<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Application\Services\ServiceExposureSynchronizer;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderLocation;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * Etapa 2.3 (Potreros, Fase 2): during the service the order follows its bulls. Served batches
 * that change paddock take the bulls with them by default (P22), a rotation moves the order
 * (P21), a batch that arrives where the bulls are joins the order (P6), and the tacto is read
 * per batch the females were with the bulls in.
 */
class ServiceFollowsBatchesTest extends VeterinaryTestCase
{
    private const START = '2026-12-05';
    private const MOVE = '2026-12-07';
    private const LATER = '2026-12-10';

    private Batch $cows;
    private Batch $heifers;
    private Batch $torada;
    private Batch $empties;
    private Paddock $south;
    private Paddock $north;
    private int $activityId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activityId = (int) Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría'])->id;
        $this->cows = $this->batch('Vientres 1');
        $this->heifers = $this->batch('Vientres 2');
        $this->torada = $this->batch('Torada');
        $this->empties = $this->batch('Vacías');
        $this->south = $this->paddock('Potrero Sur');
        $this->north = $this->paddock('Potrero Norte');
        foreach ([$this->cows, $this->heifers] as $batch) {
            $this->stay($batch, $this->south);
        }
        for ($n = 1; $n <= 3; $n++) {
            $this->female("V-00{$n}", $this->cows);
            $this->female("Q-00{$n}", $this->heifers);
        }
    }

    public function test_a_rotation_takes_both_batches_and_the_bulls_without_cutting_the_exposure(): void
    {
        $orderId = $this->startOnBoth();

        $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE])->assertOk();

        $this->assertSame($this->north->id, (int) $this->openLocation($orderId)->paddock_id);
        $this->assertSame(self::MOVE, ServiceOrderLocation::where('service_order_id', $orderId)->where('paddock_id', $this->south->id)->value('left_on')?->format('Y-m-d'));
        $this->assertSame(2, ServiceOrderBatch::where('service_order_id', $orderId)->whereNull('served_until')->count());
        $this->assertSame(6, ServiceOrderFemale::where('service_order_id', $orderId)->whereNull('exposed_until')->count());
    }

    public function test_moving_every_served_batch_by_hand_also_takes_the_bulls(): void
    {
        $orderId = $this->startOnBoth();

        $this->moveTo($this->heifers, $this->north)->assertOk();
        // One of two left: the bulls stay with the cows, the heifers stop being served.
        $this->assertSame($this->south->id, (int) $this->openLocation($orderId)->paddock_id);
        $this->assertSame('LEFT_PADDOCK', ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->heifers->id)->value('exit_reason'));
        $this->assertSame(3, ServiceOrderFemale::where('service_order_id', $orderId)->where('exit_reason', 'LEFT_PADDOCK')->count());

        // The last served batch leaves: the bulls go with it.
        $this->moveTo($this->cows, $this->north, [$this->heifers])->assertOk();
        $this->assertSame($this->north->id, (int) $this->openLocation($orderId)->paddock_id);
        // The heifers are in the paddock the bulls arrived to: they are served again from that day.
        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->heifers->id)->whereNull('served_until')->where('joined_after_start', true)->exists());
        $this->assertSame(6, ServiceOrderFemale::where('service_order_id', $orderId)->whereNull('exposed_until')->count());
    }

    public function test_bulls_said_to_stay_end_the_exposure_of_the_batches_that_left(): void
    {
        $orderId = $this->startOnBoth();

        $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE, 'bulls_stay' => true])->assertOk();

        $this->assertSame($this->south->id, (int) $this->openLocation($orderId)->paddock_id);
        $this->assertSame(0, ServiceOrderBatch::where('service_order_id', $orderId)->whereNull('served_until')->count());
        $this->assertSame(6, ServiceOrderFemale::where('service_order_id', $orderId)->where('exit_reason', 'LEFT_PADDOCK')->where('exposed_until', self::MOVE)->count());
    }

    public function test_bulls_left_alone_end_the_service_and_a_new_order_takes_them(): void
    {
        $orderId = $this->startOnBoth();
        $bull = Caravan::where('identification', 'ANTHONY-TORO-TEST-004')->sole();
        $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE, 'bulls_stay' => true])->assertOk();

        // The service ended that day; the bulls are still in the south, counted there.
        $order = $this->apiAs('GET', "/service-orders/{$orderId}")->assertOk()->json('data') ?? $this->apiAs('GET', "/service-orders/{$orderId}")->json();
        $this->assertSame(['paddock_id' => $this->south->id, 'paddock_name' => 'Potrero Sur', 'ended_on' => self::MOVE], $order['bulls_left_alone']);
        $this->assertTrue(\App\Models\ServiceOrderHistory::where('service_order_id', $orderId)->where('action_reason', 'like', 'Servicio terminado el 07/12/2026%')->exists());
        $south = collect($this->apiAs('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'))->firstWhere('id', $this->south->id);
        $this->assertTrue($south['is_occupied']);
        $this->assertSame(self::MOVE, $south['service']['ended_on']);
        $this->assertSame([$bull->id], array_column($south['bulls_serving_here'], 'caravan_id'));

        // A batch with females entering there joins nobody: the move proposes a new order and a crossing stays open.
        $newcomers = $this->batch('Vientres 3');
        $this->stay($newcomers, $this->north);
        $this->female('N-001', $newcomers);
        $preview = $this->apiAs('POST', "/batches/{$newcomers->id}/paddock-move/preview", ['paddock_id' => $this->south->id, 'date' => self::LATER])->assertOk()->json();
        $this->assertSame($orderId, $preview['lone_bulls']['order_id']);
        $this->assertSame([$bull->id], array_column($preview['lone_bulls']['bulls'], 'id'));
        $this->assertNull($preview['joins_service']);
        $this->apiAs('POST', "/batches/{$newcomers->id}/paddock-move", ['paddock_id' => $this->south->id, 'date' => self::LATER])->assertOk();
        $this->assertSame(0, ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $newcomers->id)->count());
        $crossing = \App\Models\ServiceOrderIncident::where('type', 'UNPLANNED_CROSSING')->where('paddock_id', $this->south->id)->sole();
        $this->assertSame($orderId, (int) $crossing->metadata['lone_order_id']);

        // A new order takes the bulls: the old one's torada is withdrawn that day, the crossing is settled.
        $newId = (int) $this->apiAs('POST', "/batches/{$newcomers->id}/start-service", [
            'male_caravan_ids' => [$bull->id],
            'planned_start_date' => self::LATER,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');
        $this->assertSame('BULLS_WITHDRAWN', ServiceOrder::findOrFail($orderId)->status->value ?? ServiceOrder::findOrFail($orderId)->status);
        $this->assertNull($this->openLocation($orderId));
        $this->assertSame([$bull->id], \App\Models\ServiceOrderMale::where('service_order_id', $newId)->where('status', 'ACTIVE')->pluck('male_caravan_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('RESOLVED', $crossing->fresh()->status);
        $this->assertSame($this->torada->id, (int) $bull->fresh()->batch_id);
    }

    public function test_a_batch_that_arrives_where_the_bulls_are_joins_the_order(): void
    {
        $orderId = $this->startOnBoth();
        $late = $this->batch('Vientres 3');
        $this->stay($late, $this->north);
        $cow = $this->female('L-001', $late);

        $this->moveTo($late, $this->south, [$late])->assertOk();

        $row = ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $late->id)->sole();
        $this->assertTrue((bool) $row->joined_after_start);
        $this->assertSame(self::MOVE, $row->served_from->format('Y-m-d'));
        $exposure = ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $cow->id)->sole();
        $this->assertSame(self::MOVE, $exposure->exposed_from->format('Y-m-d'));
        $this->assertSame($late->id, (int) $exposure->exposed_batch_id);
    }

    public function test_bulls_that_arrive_where_another_orders_bulls_are_join_both_services_without_merging(): void
    {
        $orderId = $this->startOnBoth();
        $other = $this->batch('Rodeo Norte');
        $this->stay($other, $this->north);
        $this->female('N-001', $other);
        $otherBull = $this->bullInTorada('ANTHONY-TORO-TEST-005');
        $otherId = (int) $this->apiAs('POST', "/batches/{$other->id}/start-service", [
            'male_caravan_ids' => [$otherBull->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');

        $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE])->assertOk();

        // Both orders' bulls are in the north, each order keeps its own batches.
        $this->assertSame($this->north->id, (int) $this->openLocation($orderId)->paddock_id);
        $this->assertSame($this->north->id, (int) $this->openLocation($otherId)->paddock_id);
        $this->assertSame(2, ServiceOrderBatch::where('service_order_id', $orderId)->whereNull('served_until')->count());
        $this->assertSame([$other->id], ServiceOrderBatch::where('service_order_id', $otherId)->whereNull('served_until')->pluck('batch_id')->all());

        // The juntada is told on both orders, each from its own side.
        $detail = fn (int $id): string => \App\Models\ServiceOrderIncident::where('service_order_id', $id)->where('type', 'SERVICES_JOINED')->sole()->detail;
        $otherCode = ServiceOrder::findOrFail($otherId)->code;
        $ownCode = ServiceOrder::findOrFail($orderId)->code;
        $this->assertStringContainsString("Esta orden pasó a {$this->north->name}, donde están los toros de {$otherCode}.", $detail($orderId));
        $this->assertStringContainsString("Los toros de {$ownCode} llegaron a {$this->north->name}, donde está esta orden.", $detail($otherId));
        foreach ([$orderId, $otherId] as $id) {
            $this->assertStringContainsString('Desde el 07/12/2026 las dos quedan juntas', $detail($id));
        }

        // From that day the females meet the other order's bull: it is a candidate sire, the order has no sole bull.
        $orders = app(\App\Core\Interfaces\IServiceOrderRepository::class);
        $mine = $orders->findById($orderId, $this->company->id);
        $cow = Caravan::where('identification', 'V-001')->sole();
        $this->assertContains($otherBull->id, $mine->getSireCandidateIdsFor($cow->id));
        $this->assertNull($mine->getSoleBullId());
        $this->assertSame(self::MOVE, $mine->getJoinedBullStays()[0]['joined_at']);
        $this->assertNull($mine->getJoinedBullStays()[0]['retired_at']);
    }

    public function test_two_services_split_up_each_with_its_own_bulls_unless_told_otherwise(): void
    {
        [$orderId, $otherId, $bull, $otherBull] = $this->joinedInTheNorth();

        // The preview tells who goes with whom.
        $preview = $this->apiAs('POST', "/paddocks/{$this->north->id}/rotate/preview", [
            'to_paddock_id' => $this->south->id, 'batch_ids' => [$this->cows->id, $this->heifers->id], 'date' => self::LATER,
        ])->assertOk()->json('moves.0.service.separation.0');
        $this->assertSame($otherId, $preview['order_id']);
        $this->assertSame([$bull->id], array_column($preview['own_bulls'], 'id'));
        $this->assertSame([$otherBull->id], array_column($preview['other_bulls'], 'id'));

        // The user says the other order's bull came along and ours stayed: they swap orders from that day.
        $this->apiAs('POST', "/paddocks/{$this->north->id}/rotate", [
            'to_paddock_id' => $this->south->id, 'batch_ids' => [$this->cows->id, $this->heifers->id], 'date' => self::LATER,
            'bull_ids_going' => [$otherBull->id],
        ])->assertOk();

        $this->assertSame($this->south->id, (int) $this->openLocation($orderId)->paddock_id);
        $this->assertSame($this->north->id, (int) $this->openLocation($otherId)->paddock_id);
        $active = fn (int $id): array => \App\Models\ServiceOrderMale::where('service_order_id', $id)->where('status', 'ACTIVE')->pluck('male_caravan_id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([$otherBull->id], $active($orderId));
        $this->assertSame([$bull->id], $active($otherId));

        // The juntada is settled on both orders with what happened, and the days together stay as sire evidence.
        foreach ([$orderId, $otherId] as $id) {
            $incident = \App\Models\ServiceOrderIncident::where('service_order_id', $id)->where('type', 'SERVICES_JOINED')->sole();
            $this->assertSame('RESOLVED', $incident->status);
            $this->assertStringContainsString('Se separaron el 10/12/2026', (string) $incident->resolution);
        }
        $stays = app(\App\Core\Interfaces\IServiceOrderRepository::class)->findById($orderId, $this->company->id)->getJoinedBullStays();
        $this->assertSame([[$otherBull->id, self::MOVE, self::LATER]], array_map(static fn (array $s): array => [$s['male_caravan_id'], $s['joined_at'], $s['retired_at']], $stays));
    }

    public function test_a_juntada_split_up_the_day_it_began_asks_whether_they_were_together(): void
    {
        [$orderId, $otherId, , $otherBull] = $this->joinedInTheNorth();
        $back = ['to_paddock_id' => $this->south->id, 'batch_ids' => [$this->cows->id, $this->heifers->id], 'date' => self::MOVE];

        // Same day: the preview flags it and the move is not taken without an answer.
        $preview = $this->apiAs('POST', "/paddocks/{$this->north->id}/rotate/preview", $back)->assertOk()->json('moves.0.service.separation.0');
        $this->assertTrue($preview['same_day']);
        $this->apiAs('POST', "/paddocks/{$this->north->id}/rotate", $back)
            ->assertStatus(422)->assertJsonValidationErrors(['same_day_together']);

        // Some hours together: the other order's bull is a possible sire for that day.
        $this->apiAs('POST', "/paddocks/{$this->north->id}/rotate", [...$back, 'same_day_together' => true])->assertOk();
        $mine = app(\App\Core\Interfaces\IServiceOrderRepository::class)->findById($orderId, $this->company->id);
        $cow = Caravan::where('identification', 'V-001')->sole();
        $this->assertContains($otherBull->id, $mine->getSireCandidateIdsFor($cow->id));
        $this->assertSame([[$otherBull->id, self::MOVE, self::MOVE]], array_map(static fn (array $s): array => [$s['male_caravan_id'], $s['joined_at'], $s['retired_at']], $mine->getJoinedBullStays()));
        $incident = \App\Models\ServiceOrderIncident::where('service_order_id', $otherId)->where('type', 'SERVICES_JOINED')->sole();
        $this->assertStringContainsString('estuvieron juntos unas horas', (string) $incident->resolution);
    }

    public function test_a_same_day_juntada_marked_as_a_loading_mistake_adds_no_sire(): void
    {
        [$orderId, , , $otherBull] = $this->joinedInTheNorth();

        $this->apiAs('POST', "/paddocks/{$this->north->id}/rotate", [
            'to_paddock_id' => $this->south->id, 'batch_ids' => [$this->cows->id, $this->heifers->id], 'date' => self::MOVE,
            'same_day_together' => false,
        ])->assertOk();

        $mine = app(\App\Core\Interfaces\IServiceOrderRepository::class)->findById($orderId, $this->company->id);
        $cow = Caravan::where('identification', 'V-001')->sole();
        $this->assertNotContains($otherBull->id, $mine->getSireCandidateIdsFor($cow->id));
        $this->assertSame([], $mine->getJoinedBullStays());
        $incident = \App\Models\ServiceOrderIncident::where('service_order_id', $orderId)->where('type', 'SERVICES_JOINED')->sole();
        $this->assertStringStartsWith('Error de carga', (string) $incident->resolution);
    }

    public function test_a_batch_without_bulls_entering_two_services_must_say_which_it_joins(): void
    {
        [$orderId, $otherId] = $this->joinedInTheNorth();
        $late = $this->batch('Vientres 3');
        $this->stay($late, $this->south);
        $this->female('L-001', $late);

        $preview = $this->apiAs('POST', "/batches/{$late->id}/paddock-move/preview", ['paddock_id' => $this->north->id, 'date' => self::LATER])
            ->assertOk()->json('joins_service');
        $this->assertNull($preview['order_id']);
        $this->assertEqualsCanonicalizing([$orderId, $otherId], array_column($preview['options'], 'order_id'));

        $this->apiAs('POST', "/batches/{$late->id}/paddock-move", ['paddock_id' => $this->north->id, 'date' => self::LATER])
            ->assertStatus(422)->assertJsonValidationErrors('join_order_id');

        $this->apiAs('POST', "/batches/{$late->id}/paddock-move", ['paddock_id' => $this->north->id, 'date' => self::LATER, 'join_order_id' => $otherId, 'place_decisions' => $this->entering([$late])])
            ->assertOk();
        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $otherId)->where('batch_id', $late->id)->whereNull('served_until')->exists());
        $this->assertFalse(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $late->id)->exists());
    }

    public function test_a_batch_created_where_the_bulls_are_joins_the_service_and_exposes_who_enters_it(): void
    {
        $orderId = $this->startOnBoth();

        $batchId = (int) $this->createIn($this->south, ['place_decisions' => [['group' => 'batch:new', 'action' => 'INCLUDE']]])->assertCreated()->assertJsonPath('current_paddock.name', 'Potrero Sur')->json('id');

        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $batchId)->whereNull('served_until')->exists());
        $this->assertSame(0, \App\Models\ServiceOrderIncident::where('service_order_id', $orderId)->count(), 'An empty batch exposes nobody: nothing to report.');

        $cow = $this->female('L-001', Batch::findOrFail($batchId));
        app(ServiceExposureSynchronizer::class)->onMovement((int) $cow->id, null, $batchId, self::LATER, 'TRANSFER');
        $this->assertTrue(ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $cow->id)->exists());
    }

    public function test_a_batch_created_in_a_juntada_must_say_which_service_it_joins(): void
    {
        [$orderId, $otherId] = $this->joinedInTheNorth();
        $before = Batch::count();

        $this->createIn($this->north)->assertStatus(422)->assertJsonValidationErrors('join_order_id');
        $this->assertSame($before, Batch::count(), 'Without an answer the batch is not created either.');

        $batchId = (int) $this->createIn($this->north, ['join_order_id' => $otherId, 'place_decisions' => [['group' => 'batch:new', 'action' => 'INCLUDE']]])->assertCreated()->json('id');
        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $otherId)->where('batch_id', $batchId)->exists());
        $this->assertFalse(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $batchId)->exists());
    }

    public function test_loose_batches_brought_where_the_bulls_are_join_the_service_together(): void
    {
        $orderId = $this->startOnBoth();
        [$late, $later] = [$this->batch('Vientres 3'), $this->batch('Vientres 4')];
        $this->female('L-001', $late);
        $this->female('L-002', $later);

        $this->bring($this->south, [$late, $later], self::MOVE, ['place_decisions' => $this->entering([$late, $later])])->assertOk()->assertJsonCount(2, 'moves');

        $this->assertSame(2, ServiceOrderBatch::where('service_order_id', $orderId)->whereIn('batch_id', [$late->id, $later->id])->where('joined_after_start', true)->whereNull('served_until')->count());
        $this->assertSame(8, ServiceOrderFemale::where('service_order_id', $orderId)->whereNull('exposed_until')->count());
    }

    public function test_loose_batches_brought_into_a_juntada_must_say_which_service_they_join(): void
    {
        [$orderId, $otherId] = $this->joinedInTheNorth();
        $late = $this->batch('Vientres 3');
        $this->female('L-001', $late);

        $this->bring($this->north, [$late], self::LATER)->assertStatus(422)->assertJsonValidationErrors('join_order_id');
        $this->assertFalse(BatchPaddockStay::where('batch_id', $late->id)->exists());

        $this->bring($this->north, [$late], self::LATER, ['join_order_id' => $otherId, 'place_decisions' => $this->entering([$late])])->assertOk();
        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $otherId)->where('batch_id', $late->id)->whereNull('served_until')->exists());
        $this->assertFalse(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $late->id)->exists());
    }

    public function test_an_unfit_female_of_a_loose_batch_is_asked_about_before_it_meets_the_bulls(): void
    {
        $orderId = $this->startOnBoth();
        $late = $this->batch('Vientres 3');
        $this->female('L-001', $late);
        $young = $this->female('L-002', $late);
        $young->update(['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'IMMATURE']);

        $groups = $this->apiAs('POST', "/paddocks/{$this->south->id}/bring/preview", ['batch_ids' => [$late->id], 'date' => self::MOVE])->assertOk()->json('place_review.groups');
        $this->assertNotEmpty($groups);

        $this->bring($this->south, [$late], self::MOVE)->assertStatus(422);
        $this->assertFalse(BatchPaddockStay::where('batch_id', $late->id)->exists());

        $answers = array_map(static fn (array $g): array => ['group' => $g['key'], 'action' => 'ACCEPT', 'reason' => 'Prueba'], $groups);
        $this->bring($this->south, [$late], self::MOVE, ['place_decisions' => $answers])->assertOk();
        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $late->id)->exists());
        $this->assertSame($late->id, (int) $young->fresh()->batch_id);
    }

    /**
     * @param list<Batch> $batches
     * @param array<string, mixed> $extra
     */
    private function bring(Paddock $paddock, array $batches, string $date, array $extra = [])
    {
        return $this->apiAs('POST', "/paddocks/{$paddock->id}/bring", ['batch_ids' => array_map(static fn (Batch $b): int => $b->id, $batches), 'date' => $date, ...$extra]);
    }

    /** @param array<string, mixed> $extra */
    private function createIn(Paddock $paddock, array $extra = [])
    {
        $typeId = (int) \App\Models\BatchType::where('code', 'OPERATIONAL')->value('id');

        return $this->apiAs('POST', '/batches', [
            'name' => 'Lote nuevo', 'activity_id' => $this->activityId, 'batch_type_id' => $typeId, 'is_confined' => false,
            'paddock_id' => $paddock->id, 'paddock_date' => self::LATER, ...$extra,
        ]);
    }

    public function test_a_cow_moving_between_two_served_batches_stays_exposed(): void
    {
        $orderId = $this->startOnBoth();
        $cow = Caravan::where('identification', 'V-001')->sole();

        $cow->update(['batch_id' => $this->heifers->id]);
        app(ServiceExposureSynchronizer::class)->onMovement($cow->id, $this->cows->id, $this->heifers->id, self::MOVE, 'TRANSFER');

        $exposure = ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $cow->id)->sole();
        $this->assertNull($exposure->exposed_until);
        $this->assertSame($this->heifers->id, (int) $exposure->exposed_batch_id);
    }

    public function test_the_tacto_is_read_per_batch_and_the_closing_takes_the_empties_of_both(): void
    {
        $orderId = $this->startOnBoth();
        $verdicts = ['V-001' => true, 'V-002' => true, 'V-003' => false, 'Q-001' => true, 'Q-002' => false, 'Q-003' => false];
        $diagnoses = [];
        foreach ($verdicts as $tag => $pregnant) {
            $diagnoses[] = ['caravan_id' => Caravan::where('identification', $tag)->value('id'), 'is_pregnant' => $pregnant];
        }

        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->toDateString(),
            'diagnoses' => $diagnoses,
            'bull_action' => 'MOVE_NOW',
            'bull_destination_batch_id' => $this->torada->id,
            'empties_target_batch_id' => $this->empties->id,
        ])->assertStatus(200);

        $byBatch = collect($this->apiAs('GET', "/service-orders/{$orderId}/diagnosis")->assertOk()->json('by_batch'))->keyBy('batch_id');
        $this->assertSame(2, $byBatch[$this->cows->id]['pregnant']);
        $this->assertEquals(66.7, $byBatch[$this->cows->id]['pregnancy_rate']);
        $this->assertSame(1, $byBatch[$this->heifers->id]['pregnant']);
        $this->assertEquals(33.3, $byBatch[$this->heifers->id]['pregnancy_rate']);

        // The empties of both served batches left to the empties batch.
        foreach (['V-003', 'Q-002', 'Q-003'] as $tag) {
            $this->assertSame($this->empties->id, (int) Caravan::where('identification', $tag)->value('batch_id'), $tag);
        }
        $this->assertSame(0, ServiceOrderBatch::where('service_order_id', $orderId)->whereNull('served_until')->count());
        $this->assertNull($this->openLocation($orderId));
    }

    public function test_each_served_batch_sends_its_empties_to_its_own_destination(): void
    {
        $orderId = $this->startOnBoth();
        $diagnoses = [];
        foreach (['V-001' => false, 'V-002' => true, 'V-003' => true, 'Q-001' => false, 'Q-002' => false, 'Q-003' => true] as $tag => $pregnant) {
            $diagnoses[] = ['caravan_id' => Caravan::where('identification', $tag)->value('id'), 'is_pregnant' => $pregnant];
        }
        $heiferEmpties = $this->batch('Vaquillonas vacías');

        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->toDateString(),
            'diagnoses' => $diagnoses,
            'bull_action' => 'MOVE_NOW',
            'bull_destination_batch_id' => $this->torada->id,
            // The cows' empties stay in their batch: only the heifers' batch is decided.
            'empties_targets' => [['batch_id' => $this->heifers->id, 'target_batch_id' => $heiferEmpties->id]],
        ])->assertStatus(200);

        $this->assertSame($this->cows->id, (int) Caravan::where('identification', 'V-001')->value('batch_id'));
        foreach (['Q-001', 'Q-002'] as $tag) {
            $this->assertSame($heiferEmpties->id, (int) Caravan::where('identification', $tag)->value('batch_id'), $tag);
        }
        $this->assertSame($this->heifers->id, (int) Caravan::where('identification', 'Q-003')->value('batch_id'));
    }

    public function test_the_order_lists_every_batch_it_serves_and_both_count_as_in_service(): void
    {
        $orderId = $this->startOnBoth();

        $batches = $this->apiAs('GET', "/service-orders/{$orderId}")->assertOk()->json('batches');
        $this->assertSame([$this->cows->id, $this->heifers->id], array_column($batches, 'batch_id'));
        $this->assertSame(['Vientres 1', 'Vientres 2'], array_column($batches, 'batch_name'));
        $this->assertSame([self::START, self::START], array_column($batches, 'served_from'));
        $this->assertSame([null, null], array_column($batches, 'served_until'));

        // The batch it was not started from is in service too: it cannot start another order.
        $this->apiAs('POST', "/batches/{$this->heifers->id}/start-service", [
            'male_caravan_ids' => [$this->bullInTorada('ANTHONY-TORO-TEST-005')->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(422);
    }

    public function test_the_move_preview_says_whose_bulls_are_with_the_batch_and_whether_they_go(): void
    {
        $orderId = $this->startOnBoth();
        $code = (string) ServiceOrder::whereKey($orderId)->value('code');

        // One of two served batches leaves: by default the bulls stay with the other one.
        $one = $this->apiAs('POST', "/batches/{$this->heifers->id}/paddock-move/preview", ['paddock_id' => $this->north->id, 'date' => self::MOVE])
            ->assertOk()->json('service');
        $this->assertSame($orderId, $one['order_id']);
        $this->assertSame($code, $one['code']);
        $this->assertSame([$this->cows->id, $this->heifers->id], array_column($one['served_batches'], 'id'));
        $this->assertFalse($one['bulls_go_by_default']);

        // A rotation takes both: the bulls go with them, the order is one more item of the rotation.
        $moves = $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate/preview", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE])
            ->assertOk()->json('moves');
        $this->assertSame([true, true], array_column(array_column($moves, 'service'), 'bulls_go_by_default'));

        // The paddock says which service runs in it and where the bulls can be let out.
        $south = collect($this->apiAs('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'))->firstWhere('id', $this->south->id);
        $this->assertSame(['order_id' => $orderId, 'code' => $code, 'ended_on' => null, 'together' => []], $south['service']);
        $this->assertSame([3, 3], array_column($south['batches'], 'females'));

        // A batch nobody serves carries no service.
        $this->assertNull($this->apiAs('POST', "/batches/{$this->empties->id}/paddock-move/preview", ['paddock_id' => $this->north->id, 'date' => self::MOVE])
            ->assertOk()->json('service'));
    }

    public function test_a_paddock_counts_the_bulls_serving_in_it_and_they_stay_in_their_torada(): void
    {
        $this->stay($this->torada, $this->north);
        $orderId = $this->startOnBoth();
        $bull = Caravan::where('identification', 'ANTHONY-TORO-TEST-004')->sole();

        $paddocks = collect($this->apiAs('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'));
        $south = $paddocks->firstWhere('id', $this->south->id);
        $north = $paddocks->firstWhere('id', $this->north->id);

        // South: its batches plus the bull serving them; north: the Torada without him.
        $this->assertSame(array_sum(array_column($south['batches'], 'heads')) + 1, $south['heads']);
        $this->assertSame([$bull->id], array_column($south['bulls_serving_here'], 'caravan_id'));
        $this->assertSame('Torada', $south['bulls_serving_here'][0]['batch_name']);
        $this->assertSame(array_sum(array_column($north['batches'], 'heads')) - 1, $north['heads']);
        $this->assertSame($this->south->id, $north['bulls_serving_away'][0]['paddock_id']);
        $this->assertSame(1, collect($north['batches'])->firstWhere('id', $this->torada->id)['serving_away']);

        // He never leaves his batch.
        $this->assertSame($this->torada->id, (int) $bull->fresh()->batch_id);
        $this->assertNotNull($orderId);
    }

    /** @return array{int, int, Caravan, Caravan} both orders' bulls in the north since MOVE */
    private function joinedInTheNorth(): array
    {
        $orderId = $this->startOnBoth();
        $other = $this->batch('Rodeo Norte');
        $this->stay($other, $this->north);
        $this->female('N-001', $other);
        $otherBull = $this->bullInTorada('ANTHONY-TORO-TEST-005');
        $otherId = (int) $this->apiAs('POST', "/batches/{$other->id}/start-service", [
            'male_caravan_ids' => [$otherBull->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');
        $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE])->assertOk();

        return [$orderId, $otherId, Caravan::where('identification', 'ANTHONY-TORO-TEST-004')->sole(), $otherBull];
    }

    private function startOnBoth(): int
    {
        return (int) $this->apiAs('POST', "/batches/{$this->cows->id}/start-service", [
            'male_caravan_ids' => [$this->bullInTorada('ANTHONY-TORO-TEST-004')->id],
            'served_batch_ids' => [$this->heifers->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');
    }

    /** @param list<Batch> $entering batches the user says enter the service */
    private function moveTo(Batch $batch, Paddock $paddock, array $entering = [])
    {
        return $this->apiAs('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $paddock->id, 'date' => self::MOVE, 'place_decisions' => $this->entering($entering)]);
    }

    /**
     * @param list<Batch> $batches
     * @return list<array<string, mixed>>
     */
    private function entering(array $batches): array
    {
        return array_map(static fn (Batch $b): array => ['group' => "batch:{$b->id}", 'action' => 'INCLUDE'], $batches);
    }

    private function openLocation(int $orderId): ?ServiceOrderLocation
    {
        return ServiceOrderLocation::where('service_order_id', $orderId)->whereNull('left_on')->first();
    }

    private function batch(string $name): Batch
    {
        return Batch::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'activity_id' => $this->activityId]);
    }

    private function paddock(string $name): Paddock
    {
        return Paddock::create(['company_id' => $this->company->id, 'name' => $name, 'kind' => 'PASTURE', 'area_ha' => 80, 'is_active' => true]);
    }

    private function stay(Batch $batch, Paddock $paddock): void
    {
        BatchPaddockStay::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'paddock_id' => $paddock->id, 'entered_on' => '2026-11-01', 'source' => 'MANUAL']);
    }

    private function female(string $tag, Batch $batch): Caravan
    {
        return Caravan::create(['company_id' => $this->company->id, 'batch_id' => $batch->id, 'identification' => $tag, 'sex' => 'H', 'teeth' => 4]);
    }

    private function bullInTorada(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', $tag)->firstOrFail();
        $bull->update(['batch_id' => $this->torada->id]);

        return $bull;
    }
}
