<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\SystemRole;
use App\Models\Company;
use App\Models\Paddock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/** The times a paddock was under water: recorded, corrected, ended, and told where it matters. */
class PaddockWaterloggingTest extends PaddockTestCase
{
    private Paddock $costa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 10:00:00');
        $this->costa = $this->paddock('Costa', area: '80');
    }

    public function test_a_paddock_under_water_is_told_with_its_days_and_hectares(): void
    {
        $this->assertNull($this->current()['waterlogging']);
        $this->assertNull($this->current()['waterlogging_tendency']);

        $this->record(['started_on' => '2026-12-15', 'area_ha' => '30,5', 'notes' => ' Quedó agua en el fondo '])
            ->assertCreated()
            ->assertJson(['extent' => 'PARTIAL', 'extent_label' => 'Una parte', 'started_on' => '2026-12-15', 'ended_on' => null, 'is_current' => true, 'days' => 5, 'area_ha' => '30.50', 'notes' => 'Quedó agua en el fondo']);

        $this->assertSame('30.50', $this->current()['waterlogging']['area_ha']);
        $this->assertSame(5, $this->current()['waterlogging']['days']);
    }

    public function test_when_the_water_is_gone_it_stays_in_the_history_and_the_paddock_is_dry(): void
    {
        $id = $this->record(['started_on' => '2026-08-10', 'area_ha' => '30'])->json('id');
        $this->correct($id, ['started_on' => '2026-08-10', 'area_ha' => '30', 'ended_on' => '2026-09-02'])
            ->assertOk()->assertJson(['is_current' => false, 'days' => 23]);

        $this->assertNull($this->current()['waterlogging']);
        $this->api('GET', "/paddocks/{$this->costa->id}/waterloggings")->assertOk()->assertJsonCount(1)->assertJsonPath('0.days', 23);
    }

    public function test_the_water_spreads_and_the_same_record_is_corrected(): void
    {
        $id = $this->record(['started_on' => '2026-12-15', 'area_ha' => '30'])->json('id');
        $this->correct($id, ['extent' => 'TOTAL', 'started_on' => '2026-12-15'])->assertOk()->assertJson(['extent' => 'TOTAL', 'area_ha' => null]);

        $this->assertDatabaseCount('paddock_waterloggings', 1);
    }

    public function test_the_tendency_counts_the_times_and_averages_the_ones_that_ended(): void
    {
        $this->record(['extent' => 'TOTAL', 'started_on' => '2025-06-05', 'ended_on' => '2025-06-25'])->assertCreated();
        $this->record(['started_on' => '2026-08-10', 'ended_on' => '2026-08-20'])->assertCreated();
        $this->record(['started_on' => '2026-12-15'])->assertCreated();

        $this->assertSame(
            ['times' => 3, 'first_on' => '2025-06-05', 'average_days' => 15, 'has_lowland' => false, 'lowland_percent' => null],
            $this->current()['waterlogging_tendency'],
        );
    }

    public function test_without_history_the_low_land_tells_the_tendency(): void
    {
        $this->environments([['UPLAND', '30'], ['SWEET_LOWLAND', '30'], ['SALINE_LOWLAND', '20']]);
        $this->assertSame(['times' => 0, 'first_on' => null, 'average_days' => null, 'has_lowland' => true, 'lowland_percent' => 63], $this->current()['waterlogging_tendency']);

        // Low land whose hectares nobody said: it is told, without a share.
        $this->environments([['SWEET_LOWLAND', '30'], ['SALINE_LOWLAND', null]]);
        $this->assertTrue($this->current()['waterlogging_tendency']['has_lowland']);
        $this->assertNull($this->current()['waterlogging_tendency']['lowland_percent']);

        $this->environments([['UPLAND', '80']]);
        $this->assertNull($this->current()['waterlogging_tendency']);
    }

    public function test_two_records_never_share_a_day(): void
    {
        $this->record(['started_on' => '2026-08-10', 'ended_on' => '2026-09-02'])->assertCreated();
        $this->record(['started_on' => '2026-12-15'])->assertCreated();

        $this->record(['started_on' => '2026-12-18'])->assertStatus(422)
            ->assertJsonPath('errors.started_on.0', 'Costa ya figura anegado desde el 15/12/2026: corregí ese registro.');
        $this->record(['started_on' => '2026-09-01', 'ended_on' => '2026-09-10'])->assertStatus(422)
            ->assertJsonPath('errors.started_on.0', 'Costa ya tiene un anegamiento del 10/08/2026 al 02/09/2026: las fechas se pisan.');
        // It would cover the open one.
        $this->record(['started_on' => '2026-12-01', 'ended_on' => '2026-12-16'])->assertStatus(422)->assertJsonValidationErrors(['started_on']);

        // The day the water left, it can come back.
        $this->record(['started_on' => '2026-09-02', 'ended_on' => '2026-09-05'])->assertCreated();
        $this->assertDatabaseCount('paddock_waterloggings', 3);
    }

    public function test_a_closed_record_is_not_reopened_over_a_later_one(): void
    {
        $id = $this->record(['started_on' => '2026-08-10', 'ended_on' => '2026-09-02'])->json('id');
        $this->record(['started_on' => '2026-12-15'])->assertCreated();

        $this->correct($id, ['started_on' => '2026-08-10', 'ended_on' => null])->assertStatus(422)->assertJsonValidationErrors(['started_on']);
    }

    public function test_the_database_refuses_two_open_records_too(): void
    {
        $this->record(['started_on' => '2026-12-15'])->assertCreated();

        $this->expectException(QueryException::class);
        DB::table('paddock_waterloggings')->insert(['company_id' => $this->company->id, 'paddock_id' => $this->costa->id, 'extent' => 'TOTAL', 'started_on' => '2026-12-18']);
    }

    public function test_wrong_data_is_refused_pointing_at_the_field(): void
    {
        $refused = function (array $data, string $field): void {
            $this->record($data)->assertStatus(422)->assertJsonValidationErrors([$field]);
        };
        $refused(['started_on' => '2026-12-21'], 'started_on');
        $refused(['started_on' => null], 'started_on');
        $refused(['ended_on' => '2026-12-21'], 'ended_on');
        $refused(['started_on' => '2026-12-15', 'ended_on' => '2026-12-15'], 'ended_on');
        $refused(['extent' => 'MUCHO'], 'extent');
        $refused(['extent' => 'TOTAL', 'area_ha' => '30'], 'area_ha');
        foreach (['0', '-3', '0.001', 'mucho', '80', '95'] as $hectares) {
            $refused(['area_ha' => $hectares], 'area_ha');
        }
        // Leaving the end out would reopen a record without saying so.
        $this->api('POST', "/paddocks/{$this->costa->id}/waterloggings", ['extent' => 'TOTAL', 'started_on' => '2026-12-15'])
            ->assertStatus(422)->assertJsonValidationErrors(['ended_on']);

        $this->assertDatabaseCount('paddock_waterloggings', 0);
    }

    public function test_pens_and_archived_paddocks_are_refused(): void
    {
        $this->record([], $this->paddock('Encierre', 'PEN'))->assertStatus(422)->assertJsonValidationErrors(['extent']);
        $this->record([], $this->paddock('Viejo', active: false))->assertStatus(422)->assertJsonValidationErrors(['extent']);
    }

    public function test_one_recorded_by_mistake_is_taken_out(): void
    {
        $id = $this->record([])->json('id');
        $norte = $this->paddock('Norte');

        $this->api('DELETE', "/paddocks/{$norte->id}/waterloggings/{$id}")->assertNotFound();
        $this->correct($id, [], $norte)->assertNotFound();
        $this->api('DELETE', "/paddocks/{$this->costa->id}/waterloggings/{$id}")->assertNoContent();
        $this->assertNull($this->current()['waterlogging']);
    }

    public function test_moving_a_batch_in_warns_and_does_not_stop_it(): void
    {
        $batch = $this->batch('Vacas');
        $this->animal('AR-1', $batch);
        $this->record(['started_on' => '2026-12-15', 'area_ha' => '30'])->assertCreated();

        $this->assertSame(['Costa está anegado en parte, desde el 15/12/2026: 30 de 80 ha con agua.'], $this->warnings($batch->id, '2026-12-20'));
        // The day before it had no water yet.
        $this->assertSame([], $this->warnings($batch->id, '2026-12-14'));

        $this->api('POST', "/batches/{$batch->id}/paddock-move", ['paddock_id' => $this->costa->id, 'date' => '2026-12-20'])->assertSuccessful();
        $this->assertDatabaseHas('batch_paddock_stays', ['batch_id' => $batch->id, 'paddock_id' => $this->costa->id]);
    }

    public function test_a_move_dated_while_it_was_under_water_tells_it_in_the_past(): void
    {
        $batch = $this->batch('Vacas');
        $this->animal('AR-1', $batch);
        $this->record(['extent' => 'TOTAL', 'started_on' => '2026-12-01', 'ended_on' => '2026-12-10'])->assertCreated();

        $this->assertSame(['Costa estaba ese día totalmente anegado, desde el 01/12/2026.'], $this->warnings($batch->id, '2026-12-05'));
        $this->assertSame([], $this->warnings($batch->id, '2026-12-10'));
    }

    public function test_another_companys_paddock_is_out_of_reach(): void
    {
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $theirs = DB::table('paddocks')->insertGetId(['company_id' => $other->id, 'name' => 'Ajeno', 'kind' => 'PASTURE', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->api('GET', "/paddocks/{$theirs}/waterloggings")->assertNotFound();
        $this->api('POST', "/paddocks/{$theirs}/waterloggings", ['extent' => 'TOTAL', 'started_on' => '2026-12-15', 'ended_on' => null])->assertNotFound();
        $this->assertDatabaseCount('paddock_waterloggings', 0);
    }

    public function test_the_foreman_records_it_and_whoever_has_no_access_to_the_batches_does_not(): void
    {
        $this->actAs(SystemRole::FOREMAN);
        $this->record([])->assertCreated();

        $this->actAs(SystemRole::VETERINARIAN);
        $this->record([])->assertForbidden();
    }

    public function test_the_migration_can_be_undone(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_23_000002_create_paddock_waterloggings_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('paddock_waterloggings'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('paddock_waterloggings'));
    }

    /** @param array<string, mixed> $data */
    private function record(array $data, ?Paddock $paddock = null): TestResponse
    {
        return $this->api('POST', '/paddocks/' . ($paddock ?? $this->costa)->id . '/waterloggings', $this->body($data));
    }

    /** @param array<string, mixed> $data */
    private function correct(int $id, array $data, ?Paddock $paddock = null): TestResponse
    {
        return $this->api('PUT', '/paddocks/' . ($paddock ?? $this->costa)->id . "/waterloggings/{$id}", $this->body($data));
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function body(array $data): array
    {
        return $data + ['extent' => 'PARTIAL', 'started_on' => '2026-12-15', 'ended_on' => null];
    }

    /** @param list<array{0: string, 1: ?string}> $rows */
    private function environments(array $rows): void
    {
        $this->api('PUT', "/paddocks/{$this->costa->id}/environments", [
            'environments' => array_map(static fn (array $row): array => ['environment' => $row[0], 'area_ha' => $row[1]], $rows),
        ])->assertOk();
    }

    /** @return list<string> */
    private function warnings(int $batchId, string $date): array
    {
        return $this->api('POST', "/batches/{$batchId}/paddock-move/preview", ['paddock_id' => $this->costa->id, 'date' => $date])->assertOk()->json('warnings');
    }

    /** @return array<string, mixed> */
    private function current(): array
    {
        return collect($this->api('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'))->firstWhere('id', $this->costa->id);
    }
}
