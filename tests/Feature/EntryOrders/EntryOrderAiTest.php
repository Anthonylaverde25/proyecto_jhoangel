<?php

declare(strict_types=1);

namespace Tests\Feature\EntryOrders;

use Illuminate\Support\Facades\DB;

/**
 * The entry of bought livestock from an AI client: a DTE loaded or corrected, and its head received
 * by count. The same rules as the screen; the order's plan is never changed; head sent elsewhere
 * than planned leave a deviation with its reason, and every difference with the DTE says why.
 */
class EntryOrderAiTest extends EntryOrderTestCase
{
    /**
     * 40 calves (25 males, 15 females) with a plan: by sex to two batches, or all to one.
     *
     * @param list<array<string, mixed>> $destinations
     * @return array<string, mixed>
     */
    private function plannedOrder(array $destinations): array
    {
        return $this->createOrder(['destinations' => $destinations])->assertCreated()->json('order');
    }

    public function test_loading_a_dte_is_traced_and_its_excess_keeps_the_reason(): void
    {
        $order = $this->createOrder()->assertCreated()->json('order');

        $response = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-dtes", $this->dte(42, [
            'dte_number' => '240010',
            'excess_reason' => 'El vendedor sumó dos de otra tropa',
        ]))->assertCreated();

        $after = $response->json('order');
        $this->assertSame('240010', $after['dtes'][0]['dte_number']);
        $excess = collect($after['incidents'])->firstWhere('type', 'EXCESS_HEAD');
        $this->assertStringContainsString('Motivo: El vendedor sumó dos de otra tropa', $excess['detail']);

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['assistant', 'entry_dte.load', 'entry_order'], [$trace->channel, $trace->action, $trace->subject_type]);
        $this->assertSame($order['id'], (int) $trace->subject_id);
        $this->assertStringStartsWith('DTE 240010 · 42 cab.', $trace->summary);
    }

    public function test_a_dry_run_answers_as_the_write_would_and_keeps_nothing(): void
    {
        $order = $this->createOrder()->assertCreated()->json('order');
        // The seeded tenant already brings the sample ING-03 order: only what this write adds counts.
        $dtes = DB::table('entry_order_dtes')->count();
        $incidents = DB::table('entry_order_incidents')->count();

        $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-dtes", $this->dte(42, [
            'dte_number' => '240011',
            'excess_reason' => 'El vendedor sumó dos de otra tropa',
            'dry_run' => true,
        ]))->assertOk()->assertJsonPath('dry_run', true);

        $this->assertSame($dtes, DB::table('entry_order_dtes')->count());
        $this->assertSame($incidents, DB::table('entry_order_incidents')->count());
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_a_dry_run_tells_why_the_write_would_be_refused(): void
    {
        $batch = $this->ownBatch('Invernada');
        $order = $this->loadDte($this->plannedOrder([$this->destination(1, $batch->id)])['id'], 10, [
            'dte_date' => now()->toDateString(),
        ]);

        $response = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => $order['dtes'][0]['id'],
            'received_at' => now()->subDay()->toDateString(),
            'received_head_count' => 10,
            'dry_run' => true,
        ])->assertUnprocessable();

        $this->assertSame('RECEIVED_BEFORE_DTE', $response->json('header_errors.0.code'));
        $this->assertStringContainsString('(del ' . now()->format('d/m/Y') . ')', $response->json('header_errors.0.message'));
        $this->assertSame(0, (int) DB::table('entry_order_dtes')->where('entry_order_id', $order['id'])->sum('uncaravaned_head_count'));
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_correcting_the_head_of_a_dte_is_traced_with_its_reason(): void
    {
        $order = $this->loadDte($this->createOrder()->assertCreated()->json('order')['id'], 30);
        $dteId = $order['dtes'][0]['id'];

        $this->apiAs('PATCH', "/entry-orders/{$order['id']}/dtes/{$dteId}/ai-head-count", ['head_count' => 20, 'reason' => 'Dictado mal'])
            ->assertOk()
            ->assertJsonPath('order.dtes.0.head_count', 20);

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame('entry_dte.correct', $trace->action);
        $this->assertStringContainsString('30 → 20 cab. · Motivo: Dictado mal', $trace->summary);
    }

    public function test_the_order_lists_its_plan_by_group(): void
    {
        $males = $this->ownBatch('Recría Machos');
        $order = $this->plannedOrder([$this->destination(1, $males->id, 'M')]);

        $groups = collect($order['groups']);
        // One line, two breeds of the whole troop, two sexes.
        $this->assertCount(4, $groups);
        $this->assertSame(['Recría Machos', 'Recría Machos'], $groups->where('sex', 'M')->pluck('planned_batch.name')->all());
        $this->assertSame([null, null], $groups->where('sex', 'H')->pluck('planned_batch')->all());
        $this->assertSame(['Braford', 'Brangus'], $groups->where('sex', 'M')->pluck('breed_name')->values()->all());
    }

    public function test_receiving_by_count_against_a_plan_of_one_batch_records_the_deviation_and_keeps_the_plan(): void
    {
        $planned = $this->ownBatch('Lote 1');
        $other = $this->ownBatch('Lote 2');
        $order = $this->loadDte($this->plannedOrder([$this->destination(1, $planned->id)])['id'], 40);

        $response = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => $order['dtes'][0]['id'],
            'received_at' => now()->toDateString(),
            'received_head_count' => 40,
            'heads_by_batch' => [['batch_id' => $other->id, 'head_count' => 40]],
            'destination_reason' => 'El lote 1 está sin agua',
            // Not part of an AI reception: the plan stays as it was.
            'destinations' => [$this->destination(1, $other->id)],
        ])->assertOk();

        $after = $response->json('order');
        $this->assertSame([$planned->id], array_column(array_column($after['destinations'], 'batch'), 'id'));
        $deviation = $after['deviations'][0];
        $this->assertSame(['Lote 1', 'Lote 2', 40, 'El lote 1 está sin agua'], [$deviation['planned'], $deviation['actual'], $deviation['head_count'], $deviation['reason']]);

        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame('entry.receive', $trace->action);
        $this->assertStringContainsString('40 de 40 cab.', $trace->summary);
        $this->assertStringContainsString('Lote 2 40', $trace->summary);
    }

    public function test_against_a_plan_of_several_batches_the_deviation_is_declared(): void
    {
        $males = $this->ownBatch('Recría Machos');
        $females = $this->ownBatch('Recría Hembras');
        $corral = $this->ownBatch('Corral');
        $order = $this->loadDte($this->plannedOrder([
            $this->destination(1, $males->id, 'M'),
            $this->destination(1, $females->id, 'H'),
        ])['id'], 40);
        $payload = [
            'dte_id' => $order['dtes'][0]['id'],
            'received_at' => now()->toDateString(),
            'received_head_count' => 40,
            'heads_by_batch' => [
                ['batch_id' => $males->id, 'head_count' => 25],
                ['batch_id' => $females->id, 'head_count' => 10],
                ['batch_id' => $corral->id, 'head_count' => 5],
            ],
            'destination_reason' => 'Cinco terneras flacas',
        ];

        // More head declared than went to that batch: refused, nothing written.
        $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            ...$payload,
            'declared_deviations' => [['planned_batch_id' => $females->id, 'actual_batch_id' => $corral->id, 'head_count' => 6]],
        ])->assertStatus(422)->assertJsonPath('code', 'DEVIATION_EXCEEDS_SPLIT');
        $this->assertSame(0, DB::table('ai_client_writes')->count());

        $after = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            ...$payload,
            'declared_deviations' => [['planned_batch_id' => $females->id, 'actual_batch_id' => $corral->id, 'head_count' => 5]],
        ])->assertOk()->json('order');

        $this->assertCount(1, $after['deviations']);
        $deviation = $after['deviations'][0];
        $this->assertSame(['Recría Hembras', 'Corral', 5, 'Cinco terneras flacas'], [$deviation['planned'], $deviation['actual'], $deviation['head_count'], $deviation['reason']]);
    }

    public function test_head_over_the_dte_keep_the_reason_on_the_incident(): void
    {
        $batch = $this->ownBatch('Invernada');
        $order = $this->loadDte($this->plannedOrder([$this->destination(1, $batch->id)])['id'], 10);

        $after = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => $order['dtes'][0]['id'],
            'received_at' => now()->toDateString(),
            'received_head_count' => 11,
            'reason' => 'Vino un ternero al pie',
        ])->assertOk()->json('order');

        $excess = collect($after['incidents'])->firstWhere('type', 'ARRIVAL_EXCESS');
        $this->assertStringContainsString('(+1)', $excess['detail']);
        $this->assertStringContainsString('Motivo: Vino un ternero al pie', $excess['detail']);
    }

    public function test_head_over_the_dte_leave_nothing_in_transit_and_the_batches_still_list(): void
    {
        $batch = $this->ownBatch('Invernada');
        $order = $this->loadDte($this->plannedOrder([$this->destination(1, $batch->id)])['id'], 10);

        $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => $order['dtes'][0]['id'],
            'received_at' => now()->toDateString(),
            'received_head_count' => 11,
            'reason' => 'Vino un ternero al pie',
        ])->assertOk();

        // More head received than declared: in transit is zero, never negative (MySQL rejected it).
        $this->apiAs('GET', '/batches')->assertOk();
        $incoming = $this->apiAs('GET', "/batches/{$batch->id}")->assertOk()->json('incoming_entry_orders');
        $this->assertSame(0, $incoming[0]['in_transit_count']);
    }

    public function test_missing_head_keep_the_reason_given(): void
    {
        $batch = $this->ownBatch('Invernada');
        $order = $this->loadDte($this->plannedOrder([$this->destination(1, $batch->id)])['id'], 10);

        $after = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => $order['dtes'][0]['id'],
            'received_at' => now()->toDateString(),
            'received_head_count' => 9,
            'reason' => 'Murió uno en el viaje',
        ])->assertOk()->json('order');

        $missing = collect($after['incidents'])->firstWhere('type', 'MISSING_HEAD');
        $this->assertStringContainsString('Motivo: Murió uno en el viaje', $missing['detail']);
        $this->assertSame(0, $after['dtes'][0]['pending_count']);
    }

    public function test_a_dte_without_number_cannot_be_received(): void
    {
        $order = $this->createOrder()->assertCreated()->json('order');

        $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => 999999,
            'received_at' => now()->toDateString(),
            'received_head_count' => 5,
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_identifying_a_pending_caravan_creates_it_in_the_batch_and_traces_the_write(): void
    {
        $batch = $this->ownBatch('Invernada Corral');
        $order = $this->loadDte($this->plannedOrder([$this->destination(1, $batch->id)])['id'], 10, [
            'dte_date' => now()->subDays(2)->toDateString(),
        ]);
        $dteId = $order['dtes'][0]['id'];
        $receivedDay = now()->subDay()->toDateString();

        $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => $dteId,
            'received_at' => $receivedDay,
            'received_head_count' => 10,
        ])->assertOk();

        $response = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-identify", [
            'dte_id' => $dteId,
            'animals' => [[
                'caravana' => 'A-1042',
                'batch_id' => $batch->id,
                'sex' => 'M',
                'breed_text' => 'Braford',
                'weight' => 185,
                'body_condition' => 3.5,
                'arrival_findings' => ['EYE'],
            ]],
        ])->assertOk();

        $after = $response->json('order');
        $dte = $after['dtes'][0];
        $this->assertSame(9, $dte['uncaravaned_count']);
        $this->assertSame(1, $dte['caravaned_count']);
        $this->assertSame(9, $dte['pending_by_batch'][0]['head_count']);
        $this->assertSame('A-1042', $dte['animals'][0]['identification']);
        $this->assertSame($receivedDay, $dte['animals'][0]['received_at']);
        $this->assertSame($batch->id, $dte['animals'][0]['current_batch']['id']);

        $trace = DB::table('ai_client_writes')->where('action', 'entry.identify')->sole();
        $this->assertSame(['assistant', 'entry_order'], [$trace->channel, $trace->subject_type]);
        $this->assertStringContainsString('A-1042', $trace->summary);
    }

    public function test_identify_dry_run_validates_without_persisting_and_rejects_dtes_with_no_pending_heads(): void
    {
        $batch = $this->ownBatch('Invernada Corral');
        $order = $this->loadDte($this->plannedOrder([$this->destination(1, $batch->id)])['id'], 10);
        $dteId = $order['dtes'][0]['id'];

        // Before receiving by count, there are no pending heads awaiting registration.
        $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-identify", [
            'dte_id' => $dteId,
            'animals' => [['caravana' => 'A-1001', 'batch_id' => $batch->id, 'sex' => 'M', 'breed_text' => 'Braford']],
        ])->assertUnprocessable()->assertJsonPath('code', 'NO_PENDING_HEADS');

        $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-receive", [
            'dte_id' => $dteId,
            'received_at' => now()->toDateString(),
            'received_head_count' => 10,
        ])->assertOk();

        // Out-of-range weight triggers a warning in dry_run without creating any caravan or trace.
        $dry = $this->apiAs('POST', "/entry-orders/{$order['id']}/ai-identify", [
            'dte_id' => $dteId,
            'dry_run' => true,
            'animals' => [['caravana' => 'A-1002', 'batch_id' => $batch->id, 'sex' => 'M', 'breed_text' => 'Braford', 'weight' => 250]],
        ])->assertOk();

        $this->assertTrue($dry->json('dry_run'));
        $this->assertNotEmpty($dry->json('warnings'));
        $this->assertSame(0, DB::table('caravans')->where('identification', 'A-1002')->count());
        $this->assertSame(0, DB::table('ai_client_writes')->where('action', 'entry.identify')->count());
    }
}
