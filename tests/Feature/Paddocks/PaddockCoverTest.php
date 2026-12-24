<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Models\Company;
use App\Models\Paddock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** What a paddock is used for since a day, with its plants, and the history that leaves. */
class PaddockCoverTest extends PaddockTestCase
{
    private Paddock $norte;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 12:00:00');
        $this->norte = $this->paddock('Norte');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_oat_is_grazed_and_then_left_for_grain_without_sowing_again(): void
    {
        $oat = [['forage_id' => $this->forage('WHITE_OAT'), 'sown_on' => '2026-03-10']];
        $this->register('FORAGE', '2026-03-10', $oat)
            ->assertCreated()
            ->assertJsonPath('land_use_label', 'Forraje para pastoreo')
            ->assertJsonPath('life_cycle', 'ANNUAL')
            ->assertJsonPath('is_current', true);
        $this->register('CROP', '2026-07-15', $oat)->assertCreated();

        $this->history()
            ->assertJsonCount(2)
            ->assertJsonPath('0.land_use', 'CROP')
            ->assertJsonPath('0.ended_on', null)
            ->assertJsonPath('0.forages.0.sown_on', '2026-03-10')
            ->assertJsonPath('1.land_use', 'FORAGE')
            ->assertJsonPath('1.ended_on', '2026-07-15');
        $this->api('GET', '/paddocks/occupancy')->assertOk()
            ->assertJsonPath('paddocks.0.current_cover.land_use', 'CROP')
            ->assertJsonPath('paddocks.0.current_cover.forages.0.sown_on', '2026-03-10');
    }

    public function test_a_mixture_with_one_perennial_is_perennial(): void
    {
        $this->register('FORAGE', '2026-03-10', [
            ['forage_id' => $this->forage('WHITE_OAT')],
            ['forage_id' => $this->forage('ALFALFA')],
        ])->assertCreated()->assertJsonPath('life_cycle', 'PERENNIAL')->assertJsonCount(2, 'forages');
    }

    public function test_only_forage_needs_a_plant_and_none_is_repeated(): void
    {
        $this->register('FORAGE', '2026-03-10')->assertStatus(422)->assertJsonValidationErrors(['forages']);
        $oat = ['forage_id' => $this->forage('WHITE_OAT')];
        $this->register('FORAGE', '2026-03-10', [$oat, $oat])->assertStatus(422)->assertJsonValidationErrors(['forages']);
        $this->register('NATURAL', '2026-03-10')->assertCreated()->assertJsonPath('life_cycle', null);
    }

    public function test_dates_that_cannot_be_true_are_refused(): void
    {
        $this->register('NATURAL', '2026-12-23')->assertStatus(422)->assertJsonValidationErrors(['started_on']);
        $this->register('NATURAL', '2026-05-01', [], '2026-05-01')->assertStatus(422)->assertJsonValidationErrors(['ended_on']);
        $this->register('FORAGE', '2026-03-10', [['forage_id' => $this->forage('WHITE_OAT'), 'sown_on' => '2026-12-23']])
            ->assertStatus(422)->assertJsonValidationErrors(['forages.0.sown_on']);
        $this->assertDatabaseCount('paddock_forage_covers', 0);
    }

    public function test_only_the_oldest_use_may_have_an_unknown_start(): void
    {
        $this->register('NATURAL', null)->assertCreated()->assertJsonPath('started_on', null);
        $this->register('STUBBLE', null)->assertStatus(422)->assertJsonValidationErrors(['started_on']);
        $this->register('STUBBLE', '2026-06-01')->assertCreated();

        $this->history()->assertJsonPath('1.land_use', 'NATURAL')->assertJsonPath('1.ended_on', '2026-06-01');
    }

    public function test_a_new_use_starts_after_the_current_one(): void
    {
        $this->register('NATURAL', '2026-06-01')->assertCreated();

        foreach (['2026-06-01', '2026-05-01'] as $day) {
            $this->register('STUBBLE', $day)->assertStatus(422)->assertJsonValidationErrors(['started_on']);
        }
        $this->history()->assertJsonCount(1)->assertJsonPath('0.ended_on', null);
    }

    public function test_a_past_use_is_added_without_touching_the_current_one_and_never_overlaps(): void
    {
        $this->register('NATURAL', '2026-06-01')->assertCreated();

        $this->register('STUBBLE', '2026-04-01', [], '2026-06-02')->assertStatus(422)->assertJsonValidationErrors(['ended_on']);
        $this->register('STUBBLE', '2026-04-01', [], '2026-06-01')->assertCreated();
        $this->register('CROP', null, [], '2026-04-01')->assertCreated();
        $this->register('CROP', null, [], '2026-03-01')->assertStatus(422);

        $this->assertSame(['NATURAL', 'STUBBLE', 'CROP'], array_column($this->history()->json(), 'land_use'));
        $this->history()->assertJsonPath('0.ended_on', null);
    }

    public function test_a_past_use_that_does_not_fit_points_at_the_date_that_is_wrong(): void
    {
        $this->register('NATURAL', '2026-01-01', [], '2026-02-01')->assertCreated();
        $this->register('STUBBLE', '2026-06-01')->assertCreated();

        // It ends inside the current use: no start would fix it.
        $message = 'Se superpone con Rastrojo, cargado desde el 01/06/2026.';
        $this->register('CROP', null, [], '2026-07-01')->assertStatus(422)->assertJsonPath('errors.ended_on.0', $message)->assertJsonMissingPath('errors.started_on');
        $this->register('CROP', '2026-04-01', [], '2026-07-01')->assertStatus(422)->assertJsonPath('errors.ended_on.0', $message);
        // It starts inside one.
        $this->register('CROP', '2026-01-15', [], '2026-04-01')->assertStatus(422)->assertJsonValidationErrors(['started_on']);
        // It ends between two uses: what is missing is the start.
        $this->register('CROP', null, [], '2026-04-01')->assertStatus(422)->assertJsonValidationErrors(['started_on']);
        $this->register('CROP', '2026-02-01', [], '2026-04-01')->assertCreated();
    }

    public function test_taking_out_the_current_use_brings_back_the_one_it_closed(): void
    {
        $this->register('NATURAL', '2026-03-01')->assertCreated();
        $wrong = $this->register('CROP', '2026-06-01', [['forage_id' => $this->forage('WHITE_OAT')]])->json('id');

        $this->api('DELETE', "/paddocks/{$this->norte->id}/covers/{$wrong}")->assertNoContent();

        $this->history()->assertJsonCount(1)->assertJsonPath('0.land_use', 'NATURAL')->assertJsonPath('0.is_current', true);
        $this->assertDatabaseCount('paddock_cover_forages', 0);
    }

    public function test_taking_out_a_past_use_leaves_the_current_one(): void
    {
        $past = $this->register('NATURAL', '2026-03-01')->json('id');
        $this->register('CROP', '2026-06-01')->assertCreated();

        $this->api('DELETE', "/paddocks/{$this->norte->id}/covers/{$past}")->assertNoContent();

        $this->history()->assertJsonCount(1)->assertJsonPath('0.land_use', 'CROP')->assertJsonPath('0.is_current', true);
        $this->api('DELETE', "/paddocks/{$this->norte->id}/covers/{$past}")->assertNotFound();
    }

    public function test_correcting_the_plants_of_the_current_use_does_not_close_it(): void
    {
        $id = $this->register('NATURAL', null)->json('id');

        $this->correct($id, [
            ['forage_id' => $this->forage('NARROWLEAF_TREFOIL')],
            ['forage_id' => $this->forage('ANNUAL_RYEGRASS'), 'sown_on' => '2026-04-05'],
        ])->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('land_use', 'NATURAL')
            ->assertJsonPath('started_on', null)
            ->assertJsonPath('is_current', true)
            ->assertJsonCount(2, 'forages');
        $sown = array_column($this->history()->assertJsonCount(1)->json('0.forages'), 'sown_on', 'forage_id');
        $this->assertNull($sown[$this->forage('NARROWLEAF_TREFOIL')]);
        $this->assertSame('2026-04-05', $sown[$this->forage('ANNUAL_RYEGRASS')]);

        $this->correct($id, [])->assertOk()->assertJsonPath('forages', []);
        $this->assertDatabaseCount('paddock_cover_forages', 0);
    }

    public function test_a_correction_that_cannot_be_true_leaves_the_plants_as_they_were(): void
    {
        $oat = ['forage_id' => $this->forage('WHITE_OAT'), 'sown_on' => '2026-03-10'];
        $id = $this->register('FORAGE', '2026-03-10', [$oat])->json('id');
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $foreign = (int) DB::table('forages')->where('company_id', $other->id)->where('code', 'WHITE_OAT')->value('id');

        $this->correct($id, [])->assertStatus(422)->assertJsonValidationErrors(['forages']);
        $this->correct($id, [$oat, $oat])->assertStatus(422)->assertJsonValidationErrors(['forages']);
        $this->correct($id, [['forage_id' => $foreign]])->assertStatus(422)->assertJsonValidationErrors(['forages']);
        $this->correct($id, [['sown_on' => '2026-12-23'] + $oat])->assertStatus(422)->assertJsonValidationErrors(['forages.0.sown_on']);
        $this->api('PUT', "/paddocks/{$this->norte->id}/covers/{$id}/forages", [])->assertStatus(422)->assertJsonValidationErrors(['forages']);

        $this->history()->assertJsonCount(1, '0.forages')->assertJsonPath('0.forages.0.sown_on', '2026-03-10');
    }

    public function test_only_the_current_use_of_the_own_paddock_is_corrected(): void
    {
        $past = $this->register('NATURAL', '2026-03-01')->json('id');
        $current = $this->register('CROP', '2026-06-01')->json('id');
        $elsewhere = $this->paddock('Sur');

        $this->correct($past, [])->assertStatus(422)->assertJsonValidationErrors(['forages']);
        $this->api('PUT', "/paddocks/{$elsewhere->id}/covers/{$current}/forages", ['forages' => []])->assertNotFound();

        $this->norte->update(['is_active' => false]);
        $this->correct($current, [])->assertStatus(422)->assertJsonValidationErrors(['forages']);
    }

    public function test_moving_a_batch_onto_a_crop_warns_but_does_not_stop_it(): void
    {
        $corn = $this->forage('MAIZE');
        $this->register('FORAGE', '2026-03-10', [['forage_id' => $this->forage('WHITE_OAT')]])->assertCreated();
        $batch = $this->batch('Vientres');
        $move = fn (string $date, string $suffix = '/preview') => $this->api('POST', "/batches/{$batch->id}/paddock-move{$suffix}", ['paddock_id' => $this->norte->id, 'date' => $date]);

        $move('2026-12-22')->assertOk()->assertJsonPath('warnings', []);

        $this->register('CROP', '2026-10-01', [['forage_id' => $corn]])->assertCreated();
        $name = DB::table('forages')->where('id', $corn)->value('name');
        $warning = "Norte tiene un cultivo para cosecha ({$name}): los animales se lo van a comer.";

        $move('2026-10-01')->assertOk()->assertJsonPath('warnings', [$warning]);
        // Registered late: that day it was still forage.
        $move('2026-09-30')->assertOk()->assertJsonPath('warnings', []);
        $this->api('POST', "/batches/{$batch->id}/ai-paddock-move", ['paddock_id' => $this->norte->id, 'date' => '2026-12-22', 'dry_run' => true])
            ->assertOk()->assertJsonPath('moves.0.warnings', [$warning]);
        $move('2026-12-22', '')->assertOk()->assertJsonPath('to.name', 'Norte');
    }

    public function test_pens_and_archived_paddocks_have_no_use(): void
    {
        $pen = $this->paddock('Corral 1', 'PEN');
        $archived = $this->paddock('Viejo', active: false);
        foreach ([$pen, $archived] as $paddock) {
            $this->api('POST', "/paddocks/{$paddock->id}/covers", ['land_use' => 'NATURAL', 'started_on' => '2026-03-01'])
                ->assertStatus(422)->assertJsonValidationErrors(['land_use']);
        }
    }

    public function test_other_companies_paddocks_and_forages_are_out_of_reach(): void
    {
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $foreign = (int) DB::table('forages')->where('company_id', $other->id)->where('code', 'WHITE_OAT')->value('id');
        $this->register('FORAGE', '2026-03-10', [['forage_id' => $foreign]])->assertStatus(422)->assertJsonValidationErrors(['forages']);

        $theirs = DB::table('paddocks')->insertGetId(['company_id' => $other->id, 'name' => 'Ajeno', 'kind' => 'PASTURE', 'is_active' => true]);
        $this->api('GET', "/paddocks/{$theirs}/covers")->assertNotFound();
        $this->api('POST', "/paddocks/{$theirs}/covers", ['land_use' => 'NATURAL', 'started_on' => null])->assertNotFound();
    }

    /** @param list<array<string, mixed>> $forages */
    private function register(string $landUse, ?string $startedOn, array $forages = [], ?string $endedOn = null): TestResponse
    {
        return $this->api('POST', "/paddocks/{$this->norte->id}/covers", [
            'land_use' => $landUse, 'started_on' => $startedOn, 'ended_on' => $endedOn, 'forages' => $forages,
        ]);
    }

    /** @param list<array<string, mixed>> $forages */
    private function correct(int $coverId, array $forages): TestResponse
    {
        return $this->api('PUT', "/paddocks/{$this->norte->id}/covers/{$coverId}/forages", ['forages' => $forages]);
    }

    private function history(): TestResponse
    {
        return $this->api('GET', "/paddocks/{$this->norte->id}/covers")->assertOk();
    }

    private function forage(string $code): int
    {
        return (int) DB::table('forages')->where('company_id', $this->company->id)->where('code', $code)->value('id');
    }
}
