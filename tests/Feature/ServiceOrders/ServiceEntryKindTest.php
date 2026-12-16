<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Core\Interfaces\IServiceOrderRepository;
use App\Models\Batch;
use App\Models\Paddock;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderIncident;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each batch and female of a service says whether the user chose it or it was left with the bulls
 * without planning it, and an unplanned exposure only holds the batch while it lasts.
 */
class ServiceEntryKindTest extends ServiceFieldTestCase
{
    private Paddock $north;
    private Paddock $south;
    private Batch $cows;
    private Batch $fattening;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = $this->paddock('Norte');
        $this->south = $this->paddock('Sur');
        $this->cows = $this->batch('Vientres', $this->cria, $this->north, 3);
        $this->fattening = $this->batch('Vaquillonas 5', $this->invernada, $this->north, 2);
    }

    public function test_the_start_marks_the_batch_left_with_the_bulls_and_the_unfit_females_left_in_a_chosen_one(): void
    {
        $unfit = $this->female($this->cows, 'NO-APTA', ['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'IMMATURE']);

        $orderId = $this->startWithFatteningLeft([['group' => "unfit:{$this->cows->id}", 'action' => 'ACCEPT']]);

        $this->assertSame('CHOSEN', $this->row($orderId, $this->cows)->entry_kind);
        $this->assertSame('UNPLANNED', $this->row($orderId, $this->fattening)->entry_kind);
        $this->assertSame(['CHOSEN' => 3, 'UNPLANNED' => 3], $this->femalesByKind($orderId));
        $this->assertSame('UNPLANNED', $this->femaleRow($orderId, $unfit->id)->entry_kind);

        $order = $this->apiAs('GET', "/service-orders/{$orderId}")->assertOk();
        $batches = collect($order->json('batches') ?? $order->json('data.batches'))->pluck('entry_kind', 'batch_id');
        $this->assertSame(['CHOSEN', 'UNPLANNED'], [$batches[$this->cows->id], $batches[$this->fattening->id]]);
    }

    public function test_the_batch_in_service_tells_how_it_entered(): void
    {
        $this->startWithFatteningLeft();

        $batch = $this->apiAs('GET', "/batches/{$this->fattening->id}")->assertOk();
        $this->assertSame('UNPLANNED', $batch->json('active_service_order.entry_kind') ?? $batch->json('data.active_service_order.entry_kind'));
    }

    public function test_a_female_that_enters_later_takes_the_kind_of_her_batch(): void
    {
        $orderId = $this->startWithFatteningLeft();
        $outside = $this->batch('Afuera', $this->invernada, $this->south);
        $late = $this->female($outside, 'TARDE-01');

        app(\App\Application\Services\ServiceExposureSynchronizer::class)->onMovement($late->id, $outside->id, $this->fattening->id, $this->day(-5), 'TRANSFER');

        $this->assertSame('UNPLANNED', $this->femaleRow($orderId, $late->id)->entry_kind);
    }

    public function test_an_unplanned_exposure_holds_the_batch_only_while_it_lasts(): void
    {
        $heifers = $this->batch('Vaquillonas 1', $this->recria, $this->north, 2);
        $orderId = (int) $this->start($this->cows, decisions: [
            ['group' => "batch:{$this->fattening->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->south->id],
            ['group' => "batch:{$heifers->id}", 'action' => 'INCLUDE'],
        ])->assertStatus(201)->json('id');
        ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $heifers->id)->update(['entry_kind' => 'UNPLANNED']);

        $repository = app(IServiceOrderRepository::class);
        $this->assertSame('UNPLANNED', $repository->findUnclosedOrderOnBatch($heifers->id)['entry_kind']);
        $refused = $this->start($heifers, [self::BULL_2], -5)->assertStatus(422);
        $this->assertStringContainsString('está con los toros de ' . $this->code($orderId), (string) $refused->json('message'));

        $this->move($heifers, $this->south)->assertOk();
        $this->assertNull($repository->findUnclosedOrderOnBatch($heifers->id));
        $this->assertNull($this->apiAs('GET', "/batches/{$heifers->id}")->json('unclosed_service_order'));
        // Vaquillonas 5 is in the same paddock now: it is asked about too.
        $this->start($heifers, [self::BULL_2], -5, [['group' => "batch:{$this->fattening->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->paddock('Este')->id]])->assertStatus(201);
        // The chosen batch of the first order is still held by it.
        $this->assertSame($orderId, $repository->findUnclosedOrderOnBatch($this->cows->id)['id']);
    }

    public function test_the_continuation_keeps_how_each_batch_and_female_entered(): void
    {
        $orderId = $this->startWithFatteningLeft();

        $closed = $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => $this->day(0),
            'diagnoses' => array_map(static fn (int $id): array => ['caravan_id' => $id, 'is_pregnant' => false], [...$this->femaleIds($this->cows), ...$this->femaleIds($this->fattening)]),
            'bull_action' => 'STAY',
            'remaining_females_action' => 'CONTINUE_SERVICE',
        ]);
        $this->assertTrue($closed->isSuccessful(), (string) $closed->json('message'));
        $newId = (int) $closed->json('continuation_order.id');

        $this->assertGreaterThan(0, $newId);
        $this->assertSame('CHOSEN', $this->row($newId, $this->cows)->entry_kind);
        $this->assertSame('UNPLANNED', $this->row($newId, $this->fattening)->entry_kind);
        $this->assertSame(['CHOSEN' => 3, 'UNPLANNED' => 2], $this->femalesByKind($newId));
    }

    public function test_a_crossing_is_registered_as_unplanned_whatever_the_activity(): void
    {
        $bull = $this->bull(self::BULL_1);
        $this->stay($this->torada, $this->south);
        $this->move($this->fattening, $this->south)->assertOk();
        $incident = ServiceOrderIncident::where('type', 'UNPLANNED_CROSSING')->sole();

        $this->apiAs('POST', "/service-incidents/{$incident->id}/register-service", [
            'start_date' => $this->day(-10),
            'end_date' => $this->day(-2),
            'male_caravan_ids' => [$bull->id],
        ])->assertSuccessful();

        $order = ServiceOrder::where('is_unplanned', true)->sole();
        $this->assertSame('UNPLANNED', $this->row($order->id, $this->fattening)->entry_kind);
        $this->assertSame(['UNPLANNED' => 2], $this->femalesByKind($order->id));
    }

    public function test_the_migration_goes_down_and_up_keeping_one_running_order_per_batch(): void
    {
        $orderId = $this->startWithFatteningLeft();
        ServiceOrder::whereKey($orderId)->update(['is_unplanned' => true]);
        $path = 'database/migrations/tenant/2026_12_16_000001_add_entry_kind_to_service_order_batches_and_females.php';
        $migration = require base_path($path);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('service_order_batches', 'entry_kind'));
        $this->assertFalse(Schema::hasColumn('service_order_females', 'entry_kind'));
        $migration->up();

        $this->assertSame(['UNPLANNED'], ServiceOrderBatch::where('service_order_id', $orderId)->distinct()->pluck('entry_kind')->all());
        $this->assertSame(['UNPLANNED' => 5], $this->femalesByKind($orderId));
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('service_order_batches')->insert(['company_id' => $this->company->id, 'service_order_id' => $orderId, 'batch_id' => $this->cows->id, 'served_from' => $this->day(-1)]);
    }

    /** @param list<array<string, mixed>> $decisions */
    private function startWithFatteningLeft(array $decisions = []): int
    {
        return (int) $this->start($this->cows, decisions: [...$decisions, ['group' => "batch:{$this->fattening->id}", 'action' => 'ACCEPT']])
            ->assertStatus(201)
            ->json('id');
    }
}
