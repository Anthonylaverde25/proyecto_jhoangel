<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\SystemRole;
use App\Models\Company;
use App\Models\Paddock;
use App\Models\PaddockWaterTableReading;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/** The water table of a paddock: how deep it was each day it was measured, and whether it rose or fell. */
class PaddockWaterTableTest extends PaddockTestCase
{
    private Paddock $costa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 10:00:00');
        $this->costa = $this->paddock('Costa', area: '80');
    }

    public function test_the_last_reading_is_told_with_the_paddock(): void
    {
        $this->assertNull($this->current());

        $this->record(['measured_on' => '2026-11-05', 'depth_m' => '2,75', 'notes' => ' Primera '])
            ->assertCreated()
            ->assertJson(['measured_on' => '2026-11-05', 'depth_m' => '2.75', 'rise_cm' => null, 'previous_measured_on' => null, 'notes' => 'Primera']);
        $this->record(['measured_on' => '2026-12-05', 'depth_m' => '2,35'])->assertCreated()->assertJson(['rise_cm' => 40]);

        $this->assertSame('2.35', $this->current()['depth_m']);
        $this->assertSame(40, $this->current()['rise_cm']);
        $this->assertSame('2026-11-05', $this->current()['previous_measured_on']);
        $this->assertDatabaseHas('paddock_water_table_readings', ['paddock_id' => $this->costa->id, 'depth_m' => 2.35]);
        $this->assertNotNull(DB::table('paddock_water_table_readings')->value('recorded_by_user_id'));
    }

    public function test_the_history_goes_from_the_newest_whatever_the_order_it_was_loaded_in(): void
    {
        $this->record(['measured_on' => '2026-12-05', 'depth_m' => '2.35'])->assertCreated();
        $this->record(['measured_on' => '2026-10-05', 'depth_m' => '2.60'])->assertCreated();
        // A forgotten one, in the middle: it is compared with the one before it, not with the last.
        $this->record(['measured_on' => '2026-11-05', 'depth_m' => '2.75'])->assertCreated()->assertJson(['rise_cm' => -15]);

        $rows = $this->history();
        $this->assertSame(['2026-12-05', '2026-11-05', '2026-10-05'], array_column($rows, 'measured_on'));
        $this->assertSame([40, -15, null], array_column($rows, 'rise_cm'));
        $this->assertSame('2026-12-05', $this->current()['measured_on']);
    }

    public function test_a_reading_is_corrected_and_the_change_follows(): void
    {
        $this->record(['measured_on' => '2026-11-05', 'depth_m' => '2.75'])->assertCreated();
        $id = $this->record(['measured_on' => '2026-12-05', 'depth_m' => '2.35'])->json('id');

        $this->correct($id, ['measured_on' => '2026-12-05', 'depth_m' => '2.75', 'notes' => null])->assertOk()->assertJson(['depth_m' => '2.75', 'rise_cm' => 0]);
        $this->assertDatabaseCount('paddock_water_table_readings', 2);
    }

    public function test_a_paddock_has_one_reading_a_day(): void
    {
        $this->record(['measured_on' => '2026-11-05'])->assertCreated();
        $id = $this->record(['measured_on' => '2026-12-05'])->json('id');

        $this->record(['measured_on' => '2026-12-05'])->assertStatus(422)
            ->assertJsonPath('errors.measured_on.0', 'Costa ya tiene una medición del 05/12/2026: corregí esa.');
        $this->correct($id, ['measured_on' => '2026-11-05'])->assertStatus(422)->assertJsonValidationErrors(['measured_on']);
        // Another paddock, the same day.
        $this->record(['measured_on' => '2026-12-05'], $this->paddock('Norte'))->assertCreated();

        $this->expectException(QueryException::class);
        PaddockWaterTableReading::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'paddock_id' => $this->costa->id, 'measured_on' => '2026-12-05', 'depth_m' => '1']);
    }

    public function test_water_at_the_surface_is_a_reading(): void
    {
        $this->record(['depth_m' => '0'])->assertCreated()->assertJson(['depth_m' => '0.00']);
    }

    public function test_wrong_data_is_refused_pointing_at_the_field(): void
    {
        foreach (['-1', 'mucho', '', null, '235', '100'] as $depth) {
            $this->record(['depth_m' => $depth])->assertStatus(422)->assertJsonValidationErrors(['depth_m']);
        }
        $this->record(['depth_m' => '235'])->assertJsonPath('errors.depth_m.0', 'La profundidad va en metros, no en centímetros: por ejemplo 2,35.');
        foreach (['2026-12-21', null, '05/12/2026'] as $day) {
            $this->record(['measured_on' => $day])->assertStatus(422)->assertJsonValidationErrors(['measured_on']);
        }

        $this->assertDatabaseCount('paddock_water_table_readings', 0);
    }

    public function test_pens_and_archived_paddocks_are_refused(): void
    {
        $this->record([], $this->paddock('Encierre', 'PEN'))->assertStatus(422)->assertJsonValidationErrors(['depth_m']);
        $this->record([], $this->paddock('Viejo', active: false))->assertStatus(422)->assertJsonValidationErrors(['depth_m']);
    }

    public function test_one_recorded_by_mistake_is_taken_out(): void
    {
        $id = $this->record([])->json('id');
        $norte = $this->paddock('Norte');

        $this->api('DELETE', "/paddocks/{$norte->id}/water-table-readings/{$id}")->assertNotFound();
        $this->correct($id, [], $norte)->assertNotFound();
        $this->api('DELETE', "/paddocks/{$this->costa->id}/water-table-readings/{$id}")->assertNoContent();
        $this->assertNull($this->current());
    }

    public function test_another_companys_paddock_is_out_of_reach(): void
    {
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $theirs = DB::table('paddocks')->insertGetId(['company_id' => $other->id, 'name' => 'Ajeno', 'kind' => 'PASTURE', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->api('GET', "/paddocks/{$theirs}/water-table-readings")->assertNotFound();
        $this->api('POST', "/paddocks/{$theirs}/water-table-readings", ['measured_on' => '2026-12-15', 'depth_m' => '2'])->assertNotFound();
        $this->assertDatabaseCount('paddock_water_table_readings', 0);
    }

    public function test_the_foreman_records_it_and_whoever_has_no_access_to_the_batches_does_not(): void
    {
        $this->actAs(SystemRole::FOREMAN);
        $this->record([])->assertCreated();

        $this->actAs(SystemRole::VETERINARIAN);
        $this->record(['measured_on' => '2026-12-01'])->assertForbidden();
    }

    public function test_the_migration_can_be_undone(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_23_000003_create_paddock_water_table_readings_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('paddock_water_table_readings'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('paddock_water_table_readings'));
    }

    /** @param array<string, mixed> $data */
    private function record(array $data, ?Paddock $paddock = null): TestResponse
    {
        return $this->api('POST', '/paddocks/' . ($paddock ?? $this->costa)->id . '/water-table-readings', $data + ['measured_on' => '2026-12-05', 'depth_m' => '2.35']);
    }

    /** @param array<string, mixed> $data */
    private function correct(int $id, array $data, ?Paddock $paddock = null): TestResponse
    {
        return $this->api('PUT', '/paddocks/' . ($paddock ?? $this->costa)->id . "/water-table-readings/{$id}", $data + ['measured_on' => '2026-12-05', 'depth_m' => '2.35']);
    }

    /** @return list<array<string, mixed>> */
    private function history(): array
    {
        return $this->api('GET', "/paddocks/{$this->costa->id}/water-table-readings")->assertOk()->json();
    }

    /** @return array<string, mixed>|null */
    private function current(): ?array
    {
        return collect($this->api('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'))->firstWhere('id', $this->costa->id)['water_table'];
    }
}
