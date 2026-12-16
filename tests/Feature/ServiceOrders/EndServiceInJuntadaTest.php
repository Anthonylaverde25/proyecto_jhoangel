<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Core\Interfaces\IServiceOrderRepository;
use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\Paddock;
use App\Models\ServiceOrderIncident;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * Bulls leaving an order that shares a paddock with another one (a juntada). One bull out for an
 * eventuality leaves the service going on with the other order's bulls. Ending the service asks what
 * happens with its females still there: they leave the paddock, or they stay with the other order's
 * bulls, who remain possible sires until they part.
 */
class EndServiceInJuntadaTest extends VeterinaryTestCase
{
    private const START = '2026-12-05';
    private const JOINED = '2026-12-07';
    private const ENDED = '2026-12-10';
    private const PARTED = '2026-12-11';

    private Batch $cows;
    private Batch $heifers;
    private Batch $torada;
    private Paddock $south;
    private Paddock $north;
    private int $orderId;
    private int $otherId;
    private Caravan $bull;
    private Caravan $otherBull;

    protected function setUp(): void
    {
        parent::setUp();

        $activityId = (int) Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría'])->id;
        $batch = fn (string $name): Batch => Batch::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'activity_id' => $activityId]);
        $this->cows = $batch('Vientres 1');
        $this->heifers = $batch('Vientres 2');
        $this->torada = $batch('Torada');
        $other = $batch('Rodeo Norte');
        $this->south = $this->paddock('Potrero Sur');
        $this->north = $this->paddock('Potrero Norte');
        $this->stay($this->cows, $this->south);
        $this->stay($this->heifers, $this->south);
        $this->stay($other, $this->north);
        $this->female('V-001', $this->cows);
        $this->female('Q-001', $this->heifers);
        $this->female('N-001', $other);

        $this->bull = $this->bullInTorada('ANTHONY-TORO-TEST-004');
        $this->otherBull = $this->bullInTorada('ANTHONY-TORO-TEST-005');
        $this->orderId = (int) $this->apiAs('POST', "/batches/{$this->cows->id}/start-service", [
            'male_caravan_ids' => [$this->bull->id],
            'served_batch_ids' => [$this->heifers->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');
        $this->otherId = (int) $this->apiAs('POST', "/batches/{$other->id}/start-service", [
            'male_caravan_ids' => [$this->otherBull->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');

        // Both services in the north since JOINED.
        $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::JOINED])->assertOk();
    }

    public function test_the_last_bull_out_for_an_eventuality_leaves_the_service_going_on_with_the_other_orders_bulls(): void
    {
        $response = $this->apiAs('POST', "/service-orders/{$this->orderId}/retire-bull", [
            'male_caravan_id' => $this->bull->id,
            'retirement_date' => self::ENDED,
            'reason' => 'LAMENESS_FOOT',
            'destination_batch_id' => $this->torada->id,
        ])->assertOk();

        $this->assertSame(0, $response->json('remaining_active_bulls'));
        $this->assertStringContainsString('quedó sin toros propios', (string) $response->json('warning'));
        $this->assertStringContainsString('ANTHONY-TORO-TEST-005', (string) $response->json('warning'));

        // Still in service and together: the other order's bull goes on being a possible sire.
        $order = $this->order($this->orderId);
        $this->assertSame('APPROVED', $order->getStatus()->value);
        $this->assertContains($this->otherBull->id, $order->getSireCandidateIdsFor($this->cow('V-001')));
        $this->assertSame('OPEN', ServiceOrderIncident::where('service_order_id', $this->orderId)->where('type', 'SERVICES_JOINED')->sole()->status);
    }

    public function test_ending_the_service_in_a_juntada_asks_what_happens_with_its_females(): void
    {
        $preview = $this->apiAs('GET', "/service-orders/{$this->orderId}/juntada")->assertOk();
        $this->assertTrue($preview->json('requires_choice'));
        $this->assertSame($this->north->id, $preview->json('paddock.id'));
        $this->assertEqualsCanonicalizing([$this->cows->id, $this->heifers->id], array_column($preview->json('batches'), 'id'));
        $this->assertSame($this->otherId, $preview->json('sides.0.order_id'));

        $this->closeService()->assertStatus(422)->assertJsonPath('reason_code', 'FEMALES_IN_JUNTADA');
        $this->closeService(['females_after_service' => 'MOVE_OUT'])->assertStatus(422)->assertJsonPath('reason_code', 'FEMALES_PADDOCK_REQUIRED');
        $this->assertSame('APPROVED', $this->order($this->orderId)->getStatus()->value);
    }

    public function test_females_that_leave_the_paddock_end_their_service_with_the_withdrawal(): void
    {
        // The other order also shares the paddock with a third one: that juntada is not settled here.
        $third = ServiceOrderIncident::create([
            'company_id' => $this->company->id, 'service_order_id' => $this->otherId, 'paddock_id' => $this->north->id,
            'type' => 'SERVICES_JOINED', 'detail' => 'Otra juntada.', 'metadata' => ['other_order_id' => 999_999], 'status' => 'OPEN',
        ]);

        $this->closeService(['females_after_service' => 'MOVE_OUT', 'females_paddock_id' => $this->south->id])->assertOk();

        foreach ([$this->cows, $this->heifers] as $batch) {
            $this->assertSame($this->south->id, (int) BatchPaddockStay::where('batch_id', $batch->id)->whereNull('left_on')->sole()->paddock_id);
        }
        $this->assertSame(0, ServiceOrderIncident::where('type', 'FEMALES_LEFT_WITH_BULLS')->count());
        foreach ([$this->orderId, $this->otherId] as $id) {
            $incident = ServiceOrderIncident::where('service_order_id', $id)->where('type', 'SERVICES_JOINED')->where('id', '<>', $third->id)->sole();
            $this->assertSame('RESOLVED', $incident->status);
            $this->assertStringContainsString('pasaron a Potrero Sur', (string) $incident->resolution);
        }
        $this->assertSame('OPEN', $third->fresh()->status);

        // The other order's bull counted only while they were together.
        $stays = $this->order($this->orderId)->getJoinedBullStays();
        $this->assertSame([[$this->otherBull->id, self::JOINED, self::ENDED]], array_map(static fn (array $s): array => [$s['male_caravan_id'], $s['joined_at'], $s['retired_at']], $stays));
    }

    public function test_females_that_stay_with_the_other_orders_bulls_keep_them_as_possible_sires_until_they_part(): void
    {
        $this->closeService(['females_after_service' => 'STAY_WITH_BULLS'])->assertOk();

        $this->assertSame('BULLS_WITHDRAWN', $this->order($this->orderId)->getStatus()->value);
        foreach ([$this->orderId, $this->otherId] as $id) {
            $this->assertSame('RESOLVED', ServiceOrderIncident::where('service_order_id', $id)->where('type', 'SERVICES_JOINED')->sole()->status);
            $left = ServiceOrderIncident::where('service_order_id', $id)->where('type', 'FEMALES_LEFT_WITH_BULLS')->sole();
            $this->assertSame('OPEN', $left->status);
            $this->assertStringContainsString('ANTHONY-TORO-TEST-005', $left->detail);
        }

        $order = $this->order($this->orderId);
        $this->assertContains($this->otherBull->id, $order->getSireCandidateIdsFor($this->cow('V-001')));
        $this->assertSame(self::PARTED, $order->getServiceWindowFor($this->cow('V-001'), self::PARTED)['until']);

        // The cows leave: their stay with that bull ends; the heifers are still with him.
        $this->apiAs('POST', "/batches/{$this->cows->id}/paddock-move", ['paddock_id' => $this->south->id, 'date' => self::PARTED])->assertOk();
        $byBatch = [];
        foreach ($this->order($this->orderId)->getJoinedBullStays() as $stay) {
            $byBatch[$stay['batch_id'] ?? 0] = $stay['retired_at'];
        }
        $this->assertSame(self::PARTED, $byBatch[$this->cows->id]);
        $this->assertNull($byBatch[$this->heifers->id]);
        $this->assertSame('OPEN', ServiceOrderIncident::where('service_order_id', $this->orderId)->where('type', 'FEMALES_LEFT_WITH_BULLS')->sole()->status);

        // The heifers leave too: they parted from those bulls, the novedad is settled.
        $this->apiAs('POST', "/batches/{$this->heifers->id}/paddock-move", ['paddock_id' => $this->south->id, 'date' => self::PARTED])->assertOk();
        $this->assertSame(2, ServiceOrderIncident::where('type', 'FEMALES_LEFT_WITH_BULLS')->where('status', 'RESOLVED')->count());
    }

    public function test_the_ai_withdrawal_asks_about_the_females_and_records_the_answer(): void
    {
        $base = ['service_order_id' => $this->orderId, 'withdrawal_date' => self::ENDED, 'destination_batch_id' => $this->torada->id];

        $checked = $this->apiAs('POST', '/service-orders/ai-withdraw-bulls', $base + ['dry_run' => true])->assertOk();
        $this->assertSame('FEMALES_IN_JUNTADA', $checked->json('data.problems.0.kind'));
        $this->assertSame('Potrero Norte', $checked->json('data.juntada.paddock'));
        $this->assertSame(['ANTHONY-TORO-TEST-005'], $checked->json('data.juntada.other_orders.0.bulls'));

        $this->apiAs('POST', '/service-orders/ai-withdraw-bulls', $base + ['females_after_service' => 'MOVE_OUT'])
            ->assertStatus(422)->assertJsonPath('data.problems.0.kind', 'FEMALES_PADDOCK_REQUIRED');

        $this->apiAs('POST', '/service-orders/ai-withdraw-bulls', $base + ['females_after_service' => 'STAY_WITH_BULLS'])
            ->assertStatus(201)->assertJsonPath('data.recorded', true);
        $this->assertSame('OPEN', ServiceOrderIncident::where('service_order_id', $this->orderId)->where('type', 'FEMALES_LEFT_WITH_BULLS')->sole()->status);
    }

    public function test_the_ai_withdrawal_asks_how_the_females_stay_with_the_bulls_of_the_paddock_they_go_to(): void
    {
        $others = Batch::create(['company_id' => $this->company->id, 'name' => 'Rodeo Sur', 'is_active' => true, 'activity_id' => $this->cows->activity_id]);
        $this->female('S-001', $others);
        $this->apiAs('POST', "/batches/{$others->id}/paddock-move", ['paddock_id' => $this->south->id, 'date' => self::JOINED])->assertOk();
        $this->apiAs('POST', "/batches/{$others->id}/start-service", [
            'male_caravan_ids' => [$this->bullInTorada('ANTHONY-TORO-TEST-006')->id], 'planned_start_date' => self::JOINED, 'service_type' => 'single',
        ])->assertStatus(201);
        $base = [
            'service_order_id' => $this->orderId, 'withdrawal_date' => self::ENDED, 'destination_batch_id' => $this->torada->id,
            'females_after_service' => 'MOVE_OUT', 'females_paddock_id' => $this->south->id,
        ];

        $checked = $this->apiAs('POST', '/service-orders/ai-withdraw-bulls', $base + ['dry_run' => true])->assertOk();
        $this->assertSame(['PLACE_QUESTION'], array_values(array_unique(array_column($checked->json('data.problems'), 'kind'))));
        $keys = array_column(array_filter($checked->json('data.place_review.groups'), static fn (array $g): bool => $g['severity'] === 'DECIDE'), 'key');
        $this->assertEqualsCanonicalizing(["batch:{$this->cows->id}", "batch:{$this->heifers->id}"], $keys);
        $this->apiAs('POST', '/service-orders/ai-withdraw-bulls', $base)->assertStatus(422)->assertJsonPath('data.recorded', false);

        $decisions = array_map(static fn (string $key): array => ['group' => $key, 'action' => 'ACCEPT'], $keys);
        $this->apiAs('POST', '/service-orders/ai-withdraw-bulls', $base + ['place_decisions' => $decisions])
            ->assertStatus(201)->assertJsonPath('data.recorded', true);
        $this->assertSame($this->south->id, (int) BatchPaddockStay::where('batch_id', $this->cows->id)->whereNull('left_on')->sole()->paddock_id);
    }

    /** @param array<string, mixed> $extra */
    private function closeService(array $extra = [])
    {
        return $this->apiAs('POST', "/service-orders/{$this->orderId}/close-service", [
            'withdrawal_date' => self::ENDED,
            'default_destination_batch_id' => $this->torada->id,
        ] + $extra);
    }

    private function order(int $id): \App\Core\Entities\ServiceOrderEntity
    {
        return app(IServiceOrderRepository::class)->findById($id, $this->company->id);
    }

    private function cow(string $tag): int
    {
        return (int) Caravan::where('identification', $tag)->sole()->id;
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
