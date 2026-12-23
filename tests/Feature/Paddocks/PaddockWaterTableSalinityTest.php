<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\SystemRole;
use App\Core\Enums\WaterTableSalinityLevel;
use App\Models\Company;
use App\Models\Paddock;
use App\Models\PaddockWaterTableSalinity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/** The salinity of the water table of a paddock: each sample, and the range it falls in. */
class PaddockWaterTableSalinityTest extends PaddockTestCase
{
    private Paddock $costa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 10:00:00');
        $this->costa = $this->paddock('Costa', area: '80');
    }

    public function test_the_last_sample_is_told_with_the_paddock_whatever_the_order_it_was_loaded_in(): void
    {
        $this->assertNull($this->current());

        $this->record(['sampled_on' => '2026-11-06', 'salinity_ds_m' => '1,8', 'notes' => ' Laboratorio '])
            ->assertCreated()
            ->assertJson(['sampled_on' => '2026-11-06', 'salinity_ds_m' => '1.80', 'level' => 'LOW', 'level_label' => 'Poca sal', 'notes' => 'Laboratorio']);
        $this->record(['sampled_on' => '2026-04-10', 'salinity_ds_m' => '2,1'])->assertCreated();

        $this->assertSame('1.80', $this->current()['salinity_ds_m']);
        $this->assertSame(['2026-11-06', '2026-04-10'], array_column($this->history()['samples'], 'sampled_on'));
        $this->assertNotNull(DB::table('paddock_water_table_salinities')->value('recorded_by_user_id'));
    }

    public function test_it_does_not_depend_on_the_depth(): void
    {
        $this->record([])->assertCreated();

        $paddock = $this->occupancy();
        $this->assertNull($paddock['water_table']);
        $this->assertNotNull($paddock['water_table_salinity']);
    }

    public function test_the_range_changes_at_two_and_after_twelve(): void
    {
        foreach (['0' => 'LOW', '1.99' => 'LOW', '2' => 'MEDIUM', '12' => 'MEDIUM', '12.01' => 'HIGH', '27' => 'HIGH'] as $value => $level) {
            $this->assertSame($level, WaterTableSalinityLevel::fromValue((float) $value)->value, "{$value} dS/m");
        }
    }

    public function test_the_ranges_come_with_the_history_and_where_they_are_from(): void
    {
        $this->assertSame([
            'source' => 'Universidad Nacional de Río Cuarto, 2020',
            'levels' => [
                ['level' => 'LOW', 'label' => 'Poca sal', 'range' => 'Menos de 2 dS/m'],
                ['level' => 'MEDIUM', 'label' => 'Puede salar el suelo', 'range' => 'De 2 a 12 dS/m'],
                ['level' => 'HIGH', 'label' => 'Muy salada', 'range' => 'Más de 12 dS/m'],
            ],
        ], $this->history()['reference']);
    }

    public function test_a_sample_is_corrected_and_its_range_follows(): void
    {
        $id = $this->record(['salinity_ds_m' => '1.8'])->json('id');

        $this->correct($id, ['salinity_ds_m' => '18', 'notes' => null])->assertOk()->assertJson(['salinity_ds_m' => '18.00', 'level' => 'HIGH']);
        $this->assertDatabaseCount('paddock_water_table_salinities', 1);
    }

    public function test_a_paddock_has_one_sample_a_day(): void
    {
        $this->record(['sampled_on' => '2026-04-10'])->assertCreated();
        $id = $this->record(['sampled_on' => '2026-11-06'])->json('id');

        $this->record(['sampled_on' => '2026-11-06'])->assertStatus(422)
            ->assertJsonPath('errors.sampled_on.0', 'Costa ya tiene una salinidad del 06/11/2026: corregí esa.');
        $this->correct($id, ['sampled_on' => '2026-04-10'])->assertStatus(422)->assertJsonValidationErrors(['sampled_on']);
        // Another paddock, the same day.
        $this->record(['sampled_on' => '2026-11-06'], $this->paddock('Norte'))->assertCreated();

        $this->expectException(QueryException::class);
        PaddockWaterTableSalinity::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'paddock_id' => $this->costa->id, 'sampled_on' => '2026-11-06', 'salinity_ds_m' => '1']);
    }

    public function test_wrong_data_is_refused_pointing_at_the_field(): void
    {
        foreach (['-1', 'mucha', '', null, '1800', '100'] as $salinity) {
            $this->record(['salinity_ds_m' => $salinity])->assertStatus(422)->assertJsonValidationErrors(['salinity_ds_m']);
        }
        $this->record(['salinity_ds_m' => '1800'])->assertJsonPath('errors.salinity_ds_m.0', 'La salinidad va en dS/m. Si el análisis viene en µS/cm, dividilo por 1000: 1800 µS/cm son 1,8 dS/m.');
        foreach (['2026-12-21', null, '06/11/2026'] as $day) {
            $this->record(['sampled_on' => $day])->assertStatus(422)->assertJsonValidationErrors(['sampled_on']);
        }

        $this->assertDatabaseCount('paddock_water_table_salinities', 0);
    }

    public function test_pens_and_archived_paddocks_are_refused(): void
    {
        $this->record([], $this->paddock('Encierre', 'PEN'))->assertStatus(422)->assertJsonValidationErrors(['salinity_ds_m']);
        $this->record([], $this->paddock('Viejo', active: false))->assertStatus(422)->assertJsonValidationErrors(['salinity_ds_m']);
    }

    public function test_one_recorded_by_mistake_is_taken_out(): void
    {
        $id = $this->record([])->json('id');
        $norte = $this->paddock('Norte');

        $this->api('DELETE', "/paddocks/{$norte->id}/water-table-salinities/{$id}")->assertNotFound();
        $this->correct($id, [], $norte)->assertNotFound();
        $this->api('DELETE', "/paddocks/{$this->costa->id}/water-table-salinities/{$id}")->assertNoContent();
        $this->assertNull($this->current());
    }

    public function test_another_companys_paddock_is_out_of_reach(): void
    {
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $theirs = DB::table('paddocks')->insertGetId(['company_id' => $other->id, 'name' => 'Ajeno', 'kind' => 'PASTURE', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->api('GET', "/paddocks/{$theirs}/water-table-salinities")->assertNotFound();
        $this->api('POST', "/paddocks/{$theirs}/water-table-salinities", ['sampled_on' => '2026-12-15', 'salinity_ds_m' => '2'])->assertNotFound();
        $this->assertDatabaseCount('paddock_water_table_salinities', 0);
    }

    public function test_the_foreman_records_it_and_whoever_has_no_access_to_the_batches_does_not(): void
    {
        $this->actAs(SystemRole::FOREMAN);
        $this->record([])->assertCreated();

        $this->actAs(SystemRole::VETERINARIAN);
        $this->record(['sampled_on' => '2026-12-01'])->assertForbidden();
    }

    public function test_the_migration_can_be_undone(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_23_000004_create_paddock_water_table_salinities_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('paddock_water_table_salinities'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('paddock_water_table_salinities'));
    }

    /** @param array<string, mixed> $data */
    private function record(array $data, ?Paddock $paddock = null): TestResponse
    {
        return $this->api('POST', '/paddocks/' . ($paddock ?? $this->costa)->id . '/water-table-salinities', $data + ['sampled_on' => '2026-11-06', 'salinity_ds_m' => '1.8']);
    }

    /** @param array<string, mixed> $data */
    private function correct(int $id, array $data, ?Paddock $paddock = null): TestResponse
    {
        return $this->api('PUT', '/paddocks/' . ($paddock ?? $this->costa)->id . "/water-table-salinities/{$id}", $data + ['sampled_on' => '2026-11-06', 'salinity_ds_m' => '1.8']);
    }

    /** @return array{reference: array<string, mixed>, samples: list<array<string, mixed>>} */
    private function history(): array
    {
        return $this->api('GET', "/paddocks/{$this->costa->id}/water-table-salinities")->assertOk()->json();
    }

    /** @return array<string, mixed>|null */
    private function current(): ?array
    {
        return $this->occupancy()['water_table_salinity'];
    }

    /** @return array<string, mixed> */
    private function occupancy(): array
    {
        return collect($this->api('GET', '/paddocks/occupancy')->assertOk()->json('paddocks'))->firstWhere('id', $this->costa->id);
    }
}
