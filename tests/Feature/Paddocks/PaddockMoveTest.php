<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Models\BatchPaddockStay;

/** Moving a batch between paddocks, rotating a paddock, occupancy and history (Fase 1). */
class PaddockMoveTest extends PaddockTestCase
{
    public function test_a_move_closes_the_open_stay_and_opens_the_new_one_on_the_same_date(): void
    {
        $sur = $this->paddock('Sur');
        $norte = $this->paddock('Norte');
        $batch = $this->batch('Vientres 1');

        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(10)->toDateString()])->assertOk();
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $norte->id, 'date' => now()->toDateString()])
            ->assertOk()
            ->assertJsonPath('from.paddock_name', 'Sur')
            ->assertJsonPath('from.days', 10)
            ->assertJsonPath('to.name', 'Norte');

        $stays = BatchPaddockStay::where('batch_id', $batch->id)->orderBy('id')->get();
        $this->assertCount(2, $stays);
        $this->assertSame(now()->toDateString(), $stays[0]->left_on->format('Y-m-d'));
        $this->assertSame('MOVED', $stays[0]->exit_source);
        $this->assertNull($stays[1]->left_on);

        $this->api('GET', '/batches')->assertOk()->assertJsonFragment(['current_paddock' => [
            'id' => $norte->id, 'name' => 'Norte', 'kind' => 'PASTURE', 'since' => now()->toDateString(),
        ]]);
        $this->api('GET', "/batches/{$batch->id}/paddock-history")->assertOk()->assertJsonCount(2)->assertJsonPath('0.paddock_name', 'Norte');
    }

    public function test_the_preview_writes_nothing_and_shows_who_it_shares_with(): void
    {
        $sur = $this->paddock('Sur');
        $vientres2 = $this->batch('Vientres 2');
        $this->api('POST', "/batches/{$vientres2->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])->assertOk();
        $batch = $this->batch('Vientres 1');

        $this->api('POST', "/batches/{$batch->id}/paddock-move/preview", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])
            ->assertOk()
            ->assertJsonPath('from', null)
            ->assertJsonPath('shares_with.0.name', 'Vientres 2')
            ->assertJsonPath('warnings', []);

        $this->assertSame(0, BatchPaddockStay::where('batch_id', $batch->id)->count());
    }

    public function test_impossible_moves_are_refused_per_field(): void
    {
        $sur = $this->paddock('Sur');
        $archived = $this->paddock('Viejo', active: false);
        $batch = $this->batch('Vientres 1');
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(5)->toDateString()])->assertOk();

        // Future date.
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => null, 'date' => now()->addDay()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['date']);
        // Before it entered where it is.
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => null, 'date' => now()->subDays(6)->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['date']);
        // Same paddock.
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['paddock_id']);
        // Archived paddock.
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $archived->id, 'date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['paddock_id']);

        // External batch.
        $external = $this->batch('Remate 14', 'OPERATIONAL', 'RECRIA', $this->externalFarm()->id);
        $this->api('POST', "/batches/{$external->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['batch_id']);
        // The death batch holds animals that are gone: it is not a system batch, and still grazes nowhere.
        $deaths = $this->batch('Lote de Muertes', 'INTERNAL_DEATH', 'INTERNAL');
        $this->api('POST', "/batches/{$deaths->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['batch_id']);
    }

    public function test_a_batch_cannot_leave_a_paddock_before_the_day_it_left_the_last_one(): void
    {
        $sur = $this->paddock('Sur');
        $batch = $this->batch('Vientres 1');
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(10)->toDateString()])->assertOk();
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => null, 'date' => now()->subDays(3)->toDateString()])->assertOk();

        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(4)->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['date']);
    }

    public function test_quarantine_and_pen_moves_warn_but_go_through(): void
    {
        $sur = $this->paddock('Sur');
        $corral = $this->paddock('Corral de encierre', 'PEN', null);
        $quarantine = $this->batch('Cuarentena', 'QUARANTINE', 'INTERNAL');
        $quarantine->update(['is_system' => true]);
        $this->api('POST', "/batches/{$quarantine->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])->assertOk();

        $batch = $this->batch('Vientres 1');
        $batch->update(['is_confined' => false]);

        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->toDateString()])
            ->assertOk()->assertJsonCount(1, 'warnings');

        $this->api('POST', "/batches/{$batch->id}/paddock-move/preview", ['paddock_id' => $corral->id, 'date' => now()->toDateString()])
            ->assertOk()->assertJsonCount(1, 'warnings');
    }

    public function test_rotating_moves_the_chosen_batches_together(): void
    {
        $sur = $this->paddock('Sur', area: '120');
        $norte = $this->paddock('Norte');
        $v1 = $this->batch('Vientres 1');
        $v2 = $this->batch('Vientres 2');
        $torada = $this->batch('Torada');
        $start = now()->subDays(20)->toDateString();
        foreach ([$v1, $v2, $torada] as $b) {
            $this->api('POST', "/batches/{$b->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => $start])->assertOk();
        }

        $this->api('POST', "/paddocks/{$sur->id}/rotate/preview", ['to_paddock_id' => $norte->id, 'batch_ids' => [999], 'date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['batch_ids']);

        $this->api('POST', "/paddocks/{$sur->id}/rotate", ['to_paddock_id' => $norte->id, 'batch_ids' => [$v1->id, $v2->id], 'date' => now()->toDateString()])
            ->assertOk()
            ->assertJsonCount(2, 'moves')
            ->assertJsonPath('moves.0.shares_with.0.name', 'Vientres 2');

        $occupancy = $this->api('GET', '/paddocks/occupancy')->assertOk();
        $byName = collect($occupancy->json('paddocks'))->keyBy('name');
        $this->assertSame(['Torada'], array_column($byName['Sur']['batches'], 'name'));
        $this->assertSame(20, $byName['Sur']['days_occupied']);
        $this->assertCount(2, $byName['Norte']['batches']);
        $this->assertSame(0, $byName['Norte']['days_occupied']);
    }

    public function test_batches_without_a_paddock_are_brought_into_one_together_or_not_at_all(): void
    {
        $sur = $this->paddock('Sur');
        $norte = $this->paddock('Norte');
        $v1 = $this->batch('Vientres 1');
        $this->animal('RX-921', $v1);
        $empty = $this->batch('Vacío');
        $placed = $this->batch('Vientres 2');
        $today = now()->toDateString();
        $this->api('POST', "/batches/{$placed->id}/paddock-move", ['paddock_id' => $norte->id, 'date' => $today])->assertOk();

        $this->api('POST', "/paddocks/{$sur->id}/bring", ['batch_ids' => [], 'date' => $today])
            ->assertStatus(422)->assertJsonValidationErrors(['batch_ids']);
        // One of them is already in a paddock: none enters.
        $this->api('POST', "/paddocks/{$sur->id}/bring", ['batch_ids' => [$v1->id, $placed->id], 'date' => $today])
            ->assertStatus(422)->assertJsonValidationErrors(['batch_ids']);
        $external = $this->batch('Remate 14', 'OPERATIONAL', 'RECRIA', $this->externalFarm()->id);
        $this->api('POST', "/paddocks/{$sur->id}/bring", ['batch_ids' => [$v1->id, $external->id], 'date' => $today])
            ->assertStatus(422)->assertJsonValidationErrors(['batch_id']);
        $this->api('POST', "/paddocks/{$sur->id}/bring/preview", ['batch_ids' => [$v1->id, $empty->id], 'date' => $today])
            ->assertOk()->assertJsonCount(2, 'moves')->assertJsonPath('place_review', null);
        $this->assertSame(0, BatchPaddockStay::where('paddock_id', $sur->id)->count());

        $this->api('POST', "/paddocks/{$sur->id}/bring", ['batch_ids' => [$v1->id, $empty->id], 'date' => $today])
            ->assertOk()->assertJsonCount(2, 'moves')->assertJsonPath('moves.0.to.name', 'Sur');
        $this->assertSame(2, BatchPaddockStay::where('paddock_id', $sur->id)->whereNull('left_on')->where('source', 'MANUAL')->count());
    }

    public function test_occupancy_shows_resting_paddocks_and_batches_without_paddock(): void
    {
        $sur = $this->paddock('Sur');
        $this->paddock('Este');
        $batch = $this->batch('Vientres 1');
        $this->animal('RX-901', $batch);
        $this->animal('RX-902', $this->batch('Recría hembras', 'OPERATIONAL', 'RECRIA'), 'VAQUILLONA');
        $this->batch('Vacío', 'OPERATIONAL', 'RECRIA');
        $this->animal('RX-903', $this->batch('Lote de Muertes', 'INTERNAL_DEATH', 'INTERNAL'));
        $this->batch('Remate 14', 'OPERATIONAL', 'RECRIA', $this->externalFarm()->id);
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $sur->id, 'date' => now()->subDays(30)->toDateString()])->assertOk();
        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => null, 'date' => now()->subDays(7)->toDateString()])->assertOk();

        $occupancy = $this->api('GET', '/paddocks/occupancy')->assertOk();
        $byName = collect($occupancy->json('paddocks'))->keyBy('name');
        $this->assertFalse($byName['Sur']['is_occupied']);
        $this->assertSame(7, $byName['Sur']['days_resting']);
        $this->assertNull($byName['Este']['days_resting']);
        // The tenant ships with base batches: they are in no paddock either.
        $without = array_column($occupancy->json('without_paddock'), 'name');
        $this->assertContains('Vientres 1', $without);
        $this->assertContains('Recría hembras', $without);
        $this->assertNotContains('Remate 14', $without);
        // Nothing to graze: an empty batch, and the animals of the death batch.
        $this->assertNotContains('Vacío', $without);
        $this->assertNotContains('Lote de Muertes', $without);
        $empty = array_column($occupancy->json('empty_without_paddock'), 'name');
        $this->assertContains('Vacío', $empty);
        $this->assertNotContains('Vientres 1', $empty);
        $this->assertNotContains('Lote de Muertes', $empty);

        $none = array_column($this->api('GET', '/batches?paddock_id=none')->assertOk()->json(), 'name');
        $this->assertContains('Vientres 1', $none);
        $this->api('GET', "/paddocks/{$sur->id}/history")->assertOk()->assertJsonPath('0.exit_source', 'MANUAL');
    }

    public function test_occupancy_tells_the_weight_per_category_never_one_mixed_average(): void
    {
        $norte = $this->paddock('Norte');
        $vientres = $this->batch('Vientres 1');
        $vaquillonas = $this->batch('Vaquillonas 1');
        $this->weigh($this->animal('RX-911', $vientres), 400);
        $this->weigh($this->animal('RX-912', $vientres), 420);
        $this->weigh($this->animal('RX-913', $vientres, 'TERNERO'), 80);
        // Another batch with the same category adds to it; an animal with no weight is only a head.
        $this->weigh($this->animal('RX-914', $vaquillonas), 440);
        $this->animal('RX-915', $vaquillonas, 'VAQUILLONA');
        foreach ([$vientres, $vaquillonas] as $batch) {
            $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $norte->id, 'date' => now()->toDateString()])->assertOk();
        }

        $occupancy = $this->api('GET', '/paddocks/occupancy')->assertOk();
        $weights = collect(collect($occupancy->json('paddocks'))->firstWhere('name', 'Norte')['category_weights'])->keyBy('name');

        $vaca = $weights->first(fn (array $c) => $c['heads'] === 3);
        $this->assertSame(3, $vaca['weighed']);
        $this->assertEqualsWithDelta(420.0, $vaca['average_kg'], 0.01);
        $ternero = $weights->first(fn (array $c) => $c['heads'] === 1 && $c['weighed'] === 1);
        $this->assertEqualsWithDelta(80.0, $ternero['average_kg'], 0.01);
        $vaquillona = $weights->first(fn (array $c) => $c['weighed'] === 0);
        $this->assertSame(1, $vaquillona['heads']);
        $this->assertNull($vaquillona['average_kg']);
        $this->assertCount(3, $weights);
    }

    public function test_occupancy_tells_the_calves_whole_and_per_sex_across_the_batches(): void
    {
        $norte = $this->paddock('Norte');
        $vientres = $this->batch('Vientres 1');
        $recria = $this->batch('Recría 1');
        $this->weigh($this->animal('RX-921', $vientres), 400);
        $this->weigh($this->animal('RX-922', $vientres, 'TERNERO', 'M'), 90);
        $this->weigh($this->animal('RX-923', $recria, 'TERNERO', 'M'), 110);
        $this->weigh($this->animal('RX-924', $recria, 'TERNERO', 'H'), 70);
        $this->animal('RX-925', $recria, 'TERNERO', 'H');
        foreach ([$vientres, $recria] as $batch) {
            $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $norte->id, 'date' => now()->toDateString()])->assertOk();
        }

        $weights = collect(collect($this->api('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'))->firstWhere('name', 'Norte')['category_weights']);

        $this->assertCount(2, $weights);
        $calves = $weights->firstWhere('heads', 4);
        // The calf with no weight is a head, and adds no kilos.
        $this->assertSame(3, $calves['weighed']);
        $this->assertEqualsWithDelta(270.0, $calves['total_kg'], 0.01);
        $this->assertEqualsWithDelta(90.0, $calves['average_kg'], 0.01);
        $this->assertSame(['M', 'H'], array_column($calves['sexes'], 'sex'));
        $this->assertSame([2, 2], array_column($calves['sexes'], 'heads'));
        $this->assertSame([2, 1], array_column($calves['sexes'], 'weighed'));
        $this->assertEqualsWithDelta(100.0, $calves['sexes'][0]['average_kg'], 0.01);
        $this->assertEqualsWithDelta(200.0, $calves['sexes'][0]['total_kg'], 0.01);
        $this->assertEqualsWithDelta(70.0, $calves['sexes'][1]['total_kg'], 0.01);
        // A category of one sex is not told per sex.
        $this->assertNull($weights->firstWhere('heads', 1)['sexes']);
    }

    private function weigh(\App\Models\Caravan $caravan, float $kg): void
    {
        \App\Models\CaravanWeight::create([
            'caravan_id' => $caravan->id,
            'weighing_type_id' => \App\Models\WeighingType::query()->value('id'),
            'weight' => $kg,
            'current' => true,
            'weighing_date' => now()->toDateString(),
        ]);
    }

    public function test_a_new_batch_can_start_in_a_paddock(): void
    {
        $sur = $this->paddock('Sur');
        $activity = \App\Models\Activity::where('code', 'CRIA')->value('id');
        $type = \App\Models\BatchType::where('code', 'OPERATIONAL')->value('id');

        $this->api('POST', '/batches', ['name' => 'Vientres 3', 'activity_id' => $activity, 'batch_type_id' => $type, 'is_confined' => false, 'paddock_id' => $sur->id])
            ->assertCreated()
            ->assertJsonPath('current_paddock.name', 'Sur');

        $this->assertSame('BATCH_CREATED', BatchPaddockStay::first()->source);
        $this->api('GET', "/batches?paddock_id={$sur->id}")->assertOk()->assertJsonCount(1);
    }
}
