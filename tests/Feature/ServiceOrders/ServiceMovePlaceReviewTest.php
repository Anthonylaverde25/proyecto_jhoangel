<?php

declare(strict_types=1);

namespace Tests\Feature\ServiceOrders;

use App\Models\Activity;
use App\Models\Batch;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\Paddock;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderIncident;
use App\Models\ServiceOrderLocation;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * The place review of a move (follow-up of P12): a move or a rotation that brings bulls and females
 * of another batch together asks, before it is written, the same questions as «Iniciar servicio»:
 * join or move the other batch, set aside or keep its unfit females. Nothing is blocked.
 */
class ServiceMovePlaceReviewTest extends VeterinaryTestCase
{
    private const START = '2026-12-05';
    private const MOVE = '2026-12-07';

    private Batch $cows;
    private Batch $heifers;
    private Batch $neighbours;
    private Batch $torada;
    private Batch $empties;
    private Paddock $south;
    private Paddock $north;
    private Paddock $west;
    private Caravan $young;
    private int $activityId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activityId = (int) Activity::updateOrCreate(['code' => 'CRIA'], ['name' => 'Cría'])->id;
        $this->cows = $this->batch('Vientres 1');
        $this->heifers = $this->batch('Vientres 2');
        $this->neighbours = $this->batch('Recría');
        $this->torada = $this->batch('Torada');
        $this->empties = $this->batch('Vacías');
        $this->south = $this->paddock('Potrero Sur');
        $this->north = $this->paddock('Potrero Norte');
        $this->west = $this->paddock('Potrero Oeste');
        $this->stay($this->cows, $this->south);
        $this->stay($this->heifers, $this->south);
        $this->stay($this->neighbours, $this->north);
        for ($n = 1; $n <= 3; $n++) {
            $this->female("V-00{$n}", $this->cows);
            $this->female("Q-00{$n}", $this->heifers);
            $this->female("R-00{$n}", $this->neighbours);
        }
        $this->young = $this->female('R-CHICA', $this->neighbours);
        $this->young->update(['is_breeding_eligible' => false, 'breeding_exclusion_reason' => 'IMMATURE']);
    }

    public function test_the_preview_asks_about_the_batch_the_bulls_arrive_to(): void
    {
        $this->startOnBoth();

        $review = $this->rotatePreview()->assertOk()->json('place_review');

        $this->assertSame('Potrero Norte', $review['paddock']['name']);
        $this->assertSame(["batch:{$this->neighbours->id}"], array_column($review['groups'], 'key'));
        $this->assertSame(['INCLUDE', 'MOVE', 'ACCEPT'], $review['groups'][0]['options']);
        $this->assertNull($review['groups'][0]['default']);
        $this->assertSame(["batch:{$this->neighbours->id}"], array_keys($review['missing']));

        // Once it enters, its own unfit female is asked about next to the answer already given.
        $added = $this->rotatePreview(['place_decisions' => [['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE']]])->assertOk()->json('place_review');
        $this->assertSame(["batch:{$this->neighbours->id}", "unfit:{$this->neighbours->id}"], array_column($added['groups'], 'key'));
        $this->assertSame('INCLUDE', $added['groups'][0]['answer']);
        $this->assertSame(['SET_ASIDE', 'ACCEPT'], $added['groups'][1]['options']);
        $this->assertSame(["unfit:{$this->neighbours->id}"], array_keys($added['missing']));
        $this->assertSame("Recría entra al servicio {$review['order']['code']} desde el 07/12.", $added['outcome'][0]);
        $this->assertSame(['bulls' => 1, 'females' => 10], $added['exposure']);
    }

    public function test_nothing_is_asked_when_the_bulls_stay_or_nobody_is_there(): void
    {
        $this->startOnBoth();

        $this->assertNull($this->rotatePreview(['bulls_stay' => true])->assertOk()->json('place_review'));
        $this->assertNull($this->apiAs('POST', "/paddocks/{$this->south->id}/rotate/preview", ['to_paddock_id' => $this->west->id, 'date' => self::MOVE])
            ->assertOk()->json('place_review'));
    }

    public function test_a_move_that_answers_nothing_is_refused_and_nothing_moves(): void
    {
        $orderId = $this->startOnBoth();

        $refused = $this->rotate([])->assertStatus(422);

        $this->assertContains("place_decisions.batch:{$this->neighbours->id}", array_keys($refused->json('errors')));
        $this->assertSame($this->south->id, (int) $this->openLocation($orderId)->paddock_id);
        $this->assertSame($this->south->id, (int) BatchPaddockStay::where('batch_id', $this->cows->id)->whereNull('left_on')->value('paddock_id'));
    }

    public function test_joining_with_the_unfit_set_aside_keeps_her_out_of_the_service(): void
    {
        $orderId = $this->startOnBoth();

        $this->rotate([
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE'],
            ['group' => "unfit:{$this->neighbours->id}", 'action' => 'SET_ASIDE', 'destination_batch_id' => $this->empties->id],
        ])->assertOk();

        $this->assertSame($this->north->id, (int) $this->openLocation($orderId)->paddock_id);
        $this->assertTrue(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->neighbours->id)->whereNull('served_until')->exists());
        $this->assertSame($this->empties->id, (int) $this->young->fresh()->batch_id);
        $this->assertFalse(ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $this->young->id)->exists());
        $this->assertSame(3, ServiceOrderFemale::where('service_order_id', $orderId)->where('exposed_batch_id', $this->neighbours->id)->count());
        // Decided before the move: no «se sumó sin estar planificado».
        $this->assertSame(0, ServiceOrderIncident::where('service_order_id', $orderId)->whereIn('type', ['BATCH_JOINED_SERVICE', 'UNFIT_JOINED_SERVICE'])->count());
    }

    public function test_the_other_batch_moved_away_never_meets_the_bulls(): void
    {
        $orderId = $this->startOnBoth();

        $this->rotate([
            ['group' => "batch:{$this->neighbours->id}", 'action' => 'MOVE', 'destination_paddock_id' => $this->west->id],
        ])->assertOk();

        $this->assertSame($this->west->id, (int) BatchPaddockStay::where('batch_id', $this->neighbours->id)->whereNull('left_on')->value('paddock_id'));
        $this->assertFalse(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->neighbours->id)->exists());
        $this->assertSame(0, ServiceOrderFemale::where('service_order_id', $orderId)->where('exposed_batch_id', $this->neighbours->id)->count());
    }

    public function test_a_batch_entering_where_the_bulls_are_is_asked_about_itself_and_its_unfit_females(): void
    {
        $orderId = $this->startOnBoth();

        $preview = $this->apiAs('POST', "/batches/{$this->neighbours->id}/paddock-move/preview", ['paddock_id' => $this->south->id, 'date' => self::MOVE])
            ->assertOk();
        $this->assertSame(["batch:{$this->neighbours->id}"], array_column($preview->json('place_review.groups'), 'key'));
        // It is the one being moved: sending it to another paddock is not an answer.
        $this->assertSame(['INCLUDE', 'ACCEPT'], $preview->json('place_review.groups.0.options'));

        $this->apiAs('POST', "/batches/{$this->neighbours->id}/paddock-move", [
            'paddock_id' => $this->south->id,
            'date' => self::MOVE,
            'place_decisions' => [
                ['group' => "batch:{$this->neighbours->id}", 'action' => 'INCLUDE'],
                ['group' => "unfit:{$this->neighbours->id}", 'action' => 'ACCEPT', 'reason' => 'Se separa en la manga'],
            ],
        ])->assertOk();

        $this->assertTrue(ServiceOrderFemale::where('service_order_id', $orderId)->where('female_caravan_id', $this->young->id)->exists());
        $note = ServiceOrderIncident::where('service_order_id', $orderId)->where('type', 'UNWANTED_EXPOSURE')->sole();
        $this->assertStringContainsString('R-CHICA', $note->detail);
        $this->assertStringContainsString('Se separa en la manga', $note->detail);
        // Where it happened: the service moves on and the paddock holds other batches later.
        $this->assertSame($this->south->id, (int) $note->paddock_id);
        $this->assertStringContainsString('en Potrero Sur', $note->detail);
        $this->assertSame(0, ServiceOrderIncident::where('service_order_id', $orderId)->whereIn('type', ['BATCH_JOINED_SERVICE', 'UNFIT_JOINED_SERVICE'])->count());
    }

    public function test_a_move_that_never_mentions_the_review_is_refused_too(): void
    {
        $orderId = $this->startOnBoth();

        $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE])
            ->assertStatus(422)->assertJsonValidationErrors("place_decisions.batch:{$this->neighbours->id}");

        $this->assertFalse(ServiceOrderBatch::where('service_order_id', $orderId)->where('batch_id', $this->neighbours->id)->exists());
    }

    /** @param array<string, mixed> $extra */
    private function rotatePreview(array $extra = [])
    {
        return $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate/preview", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE, ...$extra]);
    }

    /** @param list<array<string, mixed>> $decisions */
    private function rotate(array $decisions)
    {
        return $this->apiAs('POST', "/paddocks/{$this->south->id}/rotate", ['to_paddock_id' => $this->north->id, 'date' => self::MOVE, 'place_decisions' => $decisions]);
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
