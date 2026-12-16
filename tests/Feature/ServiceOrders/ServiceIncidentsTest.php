<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\Paddock;
use App\Models\Pathogen;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderMale;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderIncident;
use App\Models\ServiceOrderLocation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * Etapa 2.6 (Potreros, Fase 2): the incidents of a service in a paddock. A batch that joins the
 * bulls (P6), unfit females that arrive (P12), bulls without an order next to females (P13/P16)
 * and «Registrar como servicio», also for a conception outside its service.
 */
class ServiceIncidentsTest extends VeterinaryTestCase
{
    private const START = '2026-12-05';
    private const MOVE = '2026-12-07';

    private Batch $cows;
    private Batch $torada;
    private Batch $empties;
    private Paddock $south;
    private Paddock $north;
    private int $cria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cria = (int) Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría'])->id;
        $this->cows = $this->batch('Vientres 1');
        $this->torada = $this->batch('Torada');
        $this->empties = $this->batch('Vacías');
        $this->south = $this->paddock('Potrero Sur');
        $this->north = $this->paddock('Potrero Norte');
        $this->stay($this->cows, $this->south);
        $this->stay($this->empties, $this->north);
        foreach (['V-001', 'V-002', 'V-003'] as $tag) {
            $this->female($tag, $this->cows);
        }
    }

    public function test_a_batch_moved_where_other_bulls_are_takes_its_unfit_females_with_it_and_they_can_be_set_aside(): void
    {
        $orderId = $this->startOnCows();
        $late = $this->batch('Vientres 3');
        $this->stay($late, $this->north);
        $this->female('L-001', $late);
        $immature = $this->female('Q-031', $late);
        $immature->update(['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'IMMATURE']);

        // Another service goes out where Vientres 3 is, and the user moves it to the south, where these
        // bulls are: it enters this service, with an unfit female nobody asked about.
        BatchPaddockStay::where('batch_id', $this->empties->id)->delete();
        $other = $this->batch('Vientres 4');
        $this->stay($other, $this->north);
        $this->female('M-001', $other);
        $this->apiAs('POST', "/batches/{$other->id}/start-service", [
            'male_caravan_ids' => [$this->bull('ANTHONY-TORO-TEST-005')->id],
            'planned_start_date' => self::MOVE,
            'service_type' => 'single',
            'place_decisions' => [
                ['group' => "batch:{$late->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->south->id],
                ['group' => "entry:{$late->id}", 'action' => 'INCLUDE'],
            ],
        ])->assertStatus(201);

        $this->assertSame(0, ServiceOrderIncident::where('type', 'BATCH_JOINED_SERVICE')->count());
        $unfit = ServiceOrderIncident::where('service_order_id', $orderId)->where('type', 'UNFIT_JOINED_SERVICE')->sole();
        $this->assertSame([$immature->id], $unfit->metadata['caravan_ids']);
        // It already happened: she is exposed until someone sets her aside.
        $this->assertTrue(ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $immature->id)->whereNull('exposed_until')->exists());

        $refused = $this->setAside($orderId, $unfit->id, $this->cows)->assertStatus(422);
        $this->assertStringContainsString('está en servicio', $refused->json('message'));

        $this->setAside($orderId, $unfit->id, $this->empties)->assertOk()->assertJsonPath('set_aside', ['Q-031']);

        $this->assertSame($this->empties->id, (int) $immature->fresh()->batch_id);
        $this->assertNotNull(ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $immature->id)->value('exposed_until'));
        $this->assertSame('RESOLVED', $unfit->fresh()->status);
        $this->assertStringContainsString('Apartadas a Vacías', $unfit->fresh()->resolution);
    }

    public function test_females_accepted_at_the_start_can_be_set_aside_later(): void
    {
        $immature = Caravan::where('identification', 'V-003')->firstOrFail();
        $immature->update(['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'IMMATURE']);
        $orderId = (int) $this->apiAs('POST', "/batches/{$this->cows->id}/start-service", [
            'male_caravan_ids' => [$this->bull('ANTHONY-TORO-TEST-004')->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
            'place_decisions' => [['group' => "unfit:{$this->cows->id}", 'action' => 'ACCEPT']],
        ])->assertStatus(201)->json('id');
        $accepted = ServiceOrderIncident::where('service_order_id', $orderId)->where('type', 'UNWANTED_EXPOSURE')->sole();

        $this->setAside($orderId, $accepted->id, $this->empties)->assertOk()->assertJsonPath('set_aside', ['V-003']);

        $this->assertSame($this->empties->id, (int) $immature->fresh()->batch_id);
        $this->assertSame('RESOLVED', $accepted->fresh()->status);
    }

    public function test_bulls_without_an_order_next_to_females_raise_one_crossing_without_an_order(): void
    {
        $this->stay($this->torada, $this->north);
        $this->bull('ANTHONY-TORO-TEST-005');
        $orders = ServiceOrder::count();

        $this->moveTo($this->cows, $this->north)->assertOk();
        $heifers = $this->batch('Vientres 2');
        $this->stay($heifers, $this->south);
        $this->female('Q-001', $heifers);
        $this->moveTo($heifers, $this->north)->assertOk();

        $crossing = ServiceOrderIncident::where('type', 'UNPLANNED_CROSSING')->sole();
        $this->assertNull($crossing->service_order_id);
        $this->assertSame($this->north->id, (int) $crossing->paddock_id);
        $this->assertStringContainsString('ANTHONY-TORO-TEST-005', $crossing->detail);
        $this->assertSame($orders, ServiceOrder::count());

        $listed = $this->apiAs('GET', "/service-incidents?paddock_id={$this->north->id}")->assertOk()->json('data.0');
        $this->assertSame(['REGISTER_SERVICE', 'ALREADY_SEPARATED'], $listed['actions']);
        $this->assertSame(['id' => $this->north->id, 'name' => 'Potrero Norte'], $listed['paddock']);

        // The paddock shows it where it happened.
        $north = collect($this->apiAs('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'))->firstWhere('id', $this->north->id);
        $this->assertSame([$crossing->id], array_column($north['open_incidents'], 'id'));
    }

    public function test_a_crossing_seen_in_time_is_closed_without_a_service(): void
    {
        $crossingId = $this->crossing();
        $orders = ServiceOrder::count();

        $this->apiAs('POST', "/service-incidents/{$crossingId}/resolve", ['resolution' => 'Ya se separaron: se vio a tiempo.'])->assertOk();

        $this->assertSame('RESOLVED', ServiceOrderIncident::whereKey($crossingId)->value('status'));
        $this->assertSame($orders, ServiceOrder::count());
        $this->assertSame([], $this->apiAs('GET', '/service-incidents')->json('data'));
    }

    public function test_a_crossing_registered_as_service_reaches_the_tacto_and_the_sanitary_alert(): void
    {
        $crossingId = $this->crossing();
        $bull = $this->bull('ANTHONY-TORO-TEST-005');

        $order = $this->apiAs('POST', "/service-incidents/{$crossingId}/register-service", ['start_date' => self::MOVE, 'end_date' => '2026-12-08'])
            ->assertStatus(201)->json('data.0');

        $this->assertTrue($order['is_unplanned']);
        $this->assertSame('REGISTERED', $order['kind']);
        $this->assertSame($this->torada->id, (int) $bull->fresh()->batch_id);
        $this->assertSame($this->north->id, (int) ServiceOrderLocation::where('service_order_id', $order['id'])->value('paddock_id'));
        $crossing = ServiceOrderIncident::find($crossingId);
        $this->assertSame([$order['id'], 'RESOLVED'], [(int) $crossing->service_order_id, $crossing->status]);

        $tacto = $this->apiAs('GET', "/service-orders/{$order['id']}/diagnosis")->assertOk()->json();
        $this->assertEqualsCanonicalizing(['V-001', 'V-002', 'V-003'], array_column($tacto['females'] ?? $tacto['data']['females'] ?? [], 'identification'));
        // Each female is grouped under the batch she was served in (tacto % and closing by batch).
        $this->assertSame(
            [(int) $order['batches'][0]['batch_id']],
            array_values(array_unique(array_map('intval', ServiceOrderFemale::where('service_order_id', $order['id'])->pluck('exposed_batch_id')->all())))
        );

        $pathogen = Pathogen::where('code', 'TRITRICHOMONAS_FOETUS')->firstOrFail();
        $this->apiAs('POST', "/caravans/{$bull->id}/diagnoses", ['pathogen_id' => $pathogen->id, 'diagnosis_date' => '2026-12-09', 'status' => 'CONFIRMED_POSITIVE'])->assertStatus(201);
        $alert = collect($this->apiAs('GET', '/sanitary-exposure-alerts?status=OPEN')->json())->firstWhere('bull.id', $bull->id);
        $this->assertSame(3, $alert['females_count']);
    }

    public function test_an_ai_channel_reviews_a_crossing_as_service_without_writing_anything(): void
    {
        $crossingId = $this->crossing();

        $answer = $this->apiAs('POST', "/service-incidents/{$crossingId}/ai-register-service", ['end_date' => '2026-12-08', 'dry_run' => true])
            ->assertOk()->json('data');

        $this->assertSame([true, false, self::MOVE], [$answer['dry_run'], $answer['recorded'], $answer['start_date']]);
        $this->assertSame(['ANTHONY-TORO-TEST-005'], $answer['bulls']);
        $this->assertSame([['order_id' => null, 'code' => null, 'batch_name' => 'Vientres 1', 'females' => 3]], $answer['orders']);
        $this->assertSame(0, ServiceOrder::where('is_unplanned', true)->count());
        $this->assertSame('OPEN', ServiceOrderIncident::find($crossingId)->status);
        $this->assertSame(0, DB::table('ai_client_writes')->count());
    }

    public function test_an_ai_channel_registers_a_crossing_as_service_and_leaves_its_trace(): void
    {
        $crossingId = $this->crossing();

        $answer = $this->apiAs('POST', "/service-incidents/{$crossingId}/ai-register-service", ['start_date' => self::MOVE, 'end_date' => '2026-12-08'])
            ->assertCreated()->json('data');

        $order = ServiceOrder::where('is_unplanned', true)->sole();
        $this->assertSame([(int) $order->id, $order->code], [$answer['orders'][0]['order_id'], $answer['orders'][0]['code']]);
        $this->assertSame('RESOLVED', ServiceOrderIncident::find($crossingId)->status);
        $trace = DB::table('ai_client_writes')->sole();
        $this->assertSame(['service_order.unplanned', 'service_order', (int) $order->id], [$trace->action, $trace->subject_type, (int) $trace->subject_id]);
    }

    public function test_an_ai_channel_only_registers_crossings_and_never_a_future_separation(): void
    {
        $crossingId = $this->crossing();
        $this->apiAs('POST', "/service-incidents/{$crossingId}/ai-register-service", ['end_date' => now()->addDay()->toDateString(), 'dry_run' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['end_date']);

        $incident = ServiceOrderIncident::create([
            'company_id' => $this->company->id, 'type' => 'CONCEPTION_OUTSIDE_SERVICE',
            'detail' => 'x', 'metadata' => [], 'status' => 'OPEN',
        ]);
        $this->apiAs('POST', "/service-incidents/{$incident->id}/ai-register-service", ['end_date' => '2026-10-20', 'dry_run' => true])
            ->assertStatus(422)->assertJsonPath('message', 'Por este canal sólo se registra como servicio un cruce no planificado; lo demás se resuelve desde la pantalla de la orden.');
    }

    public function test_a_conception_outside_the_service_moves_to_a_service_registered_backwards(): void
    {
        $orderId = $this->startOnCows();
        $cow = Caravan::where('identification', 'V-001')->firstOrFail();
        $gestation = CaravanGestation::create(['caravan_id' => $cow->id, 'start_date' => '2026-10-10', 'is_current' => true, 'service_order_id' => $orderId]);
        $incident = ServiceOrderIncident::create([
            'company_id' => $this->company->id,
            'service_order_id' => $orderId,
            'female_caravan_id' => $cow->id,
            'type' => 'CONCEPTION_OUTSIDE_SERVICE',
            'detail' => 'V-001: los meses declarados ponen la concepción antes del servicio.',
            'metadata' => [],
            'status' => 'OPEN',
        ]);
        $bull = $this->bull('ANTHONY-TORO-TEST-005');

        $order = $this->apiAs('POST', "/service-incidents/{$incident->id}/register-service", [
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-20',
            'male_caravan_ids' => [$bull->id],
        ])->assertStatus(201)->json('data.0');

        $this->assertTrue($order['is_unplanned']);
        $this->assertSame([$cow->id], ServiceOrderFemale::where('service_order_id', $order['id'])->pluck('female_caravan_id')->all());
        $this->assertSame($order['id'], (int) $gestation->fresh()->service_order_id);
        $this->assertSame([[$bull->id, 1]], DB::table('gestation_sires')->where('gestation_id', $gestation->id)->get(['sire_id', 'is_confirmed'])->map(fn ($r) => [(int) $r->sire_id, (int) $r->is_confirmed])->all());
        $this->assertSame([$orderId, 'RESOLVED'], [(int) $incident->fresh()->service_order_id, $incident->fresh()->status]);
    }

    public function test_only_incidents_that_name_a_service_can_register_one(): void
    {
        $orderId = $this->startOnCows();
        $incident = ServiceOrderIncident::create([
            'company_id' => $this->company->id, 'service_order_id' => $orderId, 'type' => 'BATCH_JOINED_SERVICE',
            'detail' => 'x', 'metadata' => [], 'status' => 'OPEN',
        ]);

        $this->apiAs('POST', "/service-incidents/{$incident->id}/register-service", ['start_date' => '2026-10-01', 'end_date' => '2026-10-20'])
            ->assertStatus(422)->assertJsonPath('message', 'Esta novedad no se resuelve registrando un servicio.');
    }

    public function test_a_batch_with_a_planned_service_that_joins_the_bulls_cancels_it_and_brings_its_bull(): void
    {
        $orderId = $this->startOnCows();
        $second = $this->batch('Vientres 2');
        $this->stay($second, $this->north);
        $this->female('S-001', $second);
        $plannedBull = $this->bull('ANTHONY-TORO-TEST-005');
        $plannedId = $this->plan($second, $plannedBull);

        // H4: the preview says it before the user confirms.
        $preview = $this->apiAs('POST', "/batches/{$second->id}/paddock-move/preview", ['paddock_id' => $this->south->id, 'date' => self::MOVE])->assertOk();
        $joins = $preview->json('joins_service') ?? $preview->json('data.joins_service');
        $this->assertSame($orderId, (int) $joins['order_id']);
        $this->assertSame('CANCEL', $joins['planned_orders'][0]['action']);
        $this->assertSame([$plannedBull->id], array_column($joins['planned_orders'][0]['bulls'], 'id'));
        $this->assertStringContainsString('Ahí están los toros de', implode(' ', $preview->json('warnings') ?? $preview->json('data.warnings')));

        $bullGoes = ['group' => "plan_bull:{$plannedId}:{$plannedBull->id}", 'action' => 'BULL_GOES'];
        $this->moveTo($second, $this->south, [$second], [$bullGoes])->assertOk();

        $this->assertSame('CANCELLED', ServiceOrder::whereKey($plannedId)->value('status'));
        $active = ServiceOrderMale::where('service_order_id', $orderId)->where('status', 'ACTIVE')->pluck('male_caravan_id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains($plannedBull->id, $active);
        $this->assertSame(self::MOVE, substr((string) ServiceOrderMale::where('service_order_id', $orderId)->where('male_caravan_id', $plannedBull->id)->value('joined_at'), 0, 10));
        $this->assertSame($this->torada->id, (int) $plannedBull->fresh()->batch_id);
    }

    public function test_a_planned_service_with_other_batches_only_loses_the_batch_that_joined(): void
    {
        $orderId = $this->startOnCows();
        $second = $this->batch('Vientres 2');
        $third = $this->batch('Vientres 3');
        $this->stay($second, $this->north);
        $this->stay($third, $this->north);
        $this->female('S-001', $second);
        $this->female('T-001', $third);
        $plannedBull = $this->bull('ANTHONY-TORO-TEST-005');
        $plannedId = $this->plan($second, $plannedBull, [$third]);

        $this->moveTo($second, $this->south, [$second])->assertOk();

        $this->assertSame('PLANNED', ServiceOrder::whereKey($plannedId)->value('status'));
        $this->assertSame([$third->id], ServiceOrderBatch::where('service_order_id', $plannedId)->pluck('batch_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNotContains($plannedBull->id, ServiceOrderMale::where('service_order_id', $orderId)->pluck('male_caravan_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_starting_a_service_on_a_batch_with_a_planned_one_cancels_the_plan_without_adding_its_bulls(): void
    {
        $plannedBull = $this->bull('ANTHONY-TORO-TEST-005');
        $plannedId = $this->plan($this->cows, $plannedBull);

        $orderId = $this->startOnCows();

        $this->assertSame('CANCELLED', ServiceOrder::whereKey($plannedId)->value('status'));
        $this->assertNotContains($plannedBull->id, ServiceOrderMale::where('service_order_id', $orderId)->pluck('male_caravan_id')->map(fn ($id) => (int) $id)->all());
    }

    /** @param list<Batch> $others */
    private function plan(Batch $batch, Caravan $bull, array $others = []): int
    {
        $orderId = (int) $this->apiAs('POST', '/service-orders/issue', [
            'service_method' => 'NATURAL',
            'start_date' => '2026-12-25',
            'lots' => [['batch_id' => $batch->id, 'male_caravan_ids' => [$bull->id]]],
        ])->assertSuccessful()->json('orders.0.id');
        foreach ($others as $other) {
            ServiceOrderBatch::create(['company_id' => $this->company->id, 'service_order_id' => $orderId, 'batch_id' => $other->id]);
        }

        return $orderId;
    }

    private function crossing(): int
    {
        $this->stay($this->torada, $this->north);
        $this->bull('ANTHONY-TORO-TEST-005');
        $this->moveTo($this->cows, $this->north)->assertOk();

        return (int) ServiceOrderIncident::where('type', 'UNPLANNED_CROSSING')->value('id');
    }

    public function test_the_order_detail_reads_its_place_and_incidents_and_the_bull_says_where_it_serves(): void
    {
        $orderId = $this->startOnCows();
        $late = $this->batch('Vientres 3');
        $this->stay($late, $this->north);
        $this->female('L-001', $late);
        $this->moveTo($late, $this->south, [$late])->assertOk();
        ServiceOrderIncident::create([
            'company_id' => $this->company->id, 'service_order_id' => $orderId, 'type' => 'SERVICES_JOINED',
            'detail' => 'x', 'metadata' => [], 'status' => 'OPEN',
        ]);

        $place = $this->apiAs('GET', "/service-orders/{$orderId}/place")->assertOk();
        $place->assertJsonPath('locations.0.place', 'Potrero Sur')
            ->assertJsonPath('locations.0.entered_on', self::START)
            ->assertJsonPath('locations.0.left_on', null);
        $joined = collect($place->json('incidents'))->firstWhere('type', 'SERVICES_JOINED');
        $this->assertSame(['VIEW_ORDER'], $joined['actions']);

        // The bull stays in its Torada, marked with the order and where it serves (P19).
        $bull = collect($this->apiAs('GET', '/service-orders/busy-bulls')->assertOk()->json('bulls'))
            ->firstWhere('order_id', $orderId);
        $this->assertSame('Potrero Sur', $bull['paddock_name']);
        $this->assertSame(self::START, $bull['since']);
        $this->assertTrue($bull['has_location']);
        $this->assertSame($this->torada->id, $bull['batch_id']);
    }

    private function startOnCows(): int
    {
        return (int) $this->apiAs('POST', "/batches/{$this->cows->id}/start-service", [
            'male_caravan_ids' => [$this->bull('ANTHONY-TORO-TEST-004')->id],
            'planned_start_date' => self::START,
            'service_type' => 'single',
        ])->assertStatus(201)->json('id');
    }

    private function setAside(int $orderId, int $incidentId, Batch $to)
    {
        return $this->apiAs('POST', "/service-orders/{$orderId}/incidents/{$incidentId}/set-aside", ['destination_batch_id' => $to->id, 'date' => '2026-12-08']);
    }

    /** @param list<Batch> $entering batches the user says enter the service */
    private function moveTo(Batch $batch, Paddock $paddock, array $entering = [], array $others = [])
    {
        return $this->apiAs('POST', "/batches/{$batch->id}/paddock-move", [
            'paddock_id' => $paddock->id,
            'date' => self::MOVE,
            'place_decisions' => [...array_map(static fn (Batch $b): array => ['group' => "batch:{$b->id}", 'action' => 'INCLUDE'], $entering), ...$others],
        ]);
    }

    private function code(int $orderId): string
    {
        return (string) ServiceOrder::whereKey($orderId)->value('code');
    }

    private function batch(string $name): Batch
    {
        return Batch::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'activity_id' => $this->cria]);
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

    private function bull(string $tag): Caravan
    {
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $this->company->id)->where('identification', $tag)->firstOrFail();
        $bull->update(['batch_id' => $this->torada->id]);

        return $bull;
    }
}
