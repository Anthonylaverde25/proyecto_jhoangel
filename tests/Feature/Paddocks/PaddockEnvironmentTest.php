<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Core\Enums\SystemRole;
use App\Models\Company;
use App\Models\Paddock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/** The kinds of land of a paddock: declared all at once, read with the occupancy. */
class PaddockEnvironmentTest extends PaddockTestCase
{
    private Paddock $oeste;

    protected function setUp(): void
    {
        parent::setUp();

        $this->oeste = $this->paddock('Oeste', area: '90');
    }

    public function test_a_paddock_has_several_kinds_of_land_and_they_are_listed_from_the_highest(): void
    {
        $this->save([['MIDSLOPE', '20'], ['UPLAND', '60,5'], ['SALINE_LOWLAND', null]])
            ->assertOk()
            ->assertExactJson([
                ['environment' => 'UPLAND', 'label' => 'Loma', 'area_ha' => '60.50'],
                ['environment' => 'MIDSLOPE', 'label' => 'Media loma', 'area_ha' => '20.00'],
                ['environment' => 'SALINE_LOWLAND', 'label' => 'Bajo salino o alcalino', 'area_ha' => null],
            ]);

        $this->assertSame(['UPLAND', 'MIDSLOPE', 'SALINE_LOWLAND'], array_column($this->current(), 'environment'));
        $this->assertSame(['60.50', '20.00', null], array_column($this->current(), 'area_ha'));
    }

    public function test_saving_again_replaces_the_list_and_an_empty_one_clears_it(): void
    {
        $this->save([['UPLAND', '60'], ['MIDSLOPE', '20']])->assertOk();
        $this->save([['UPLAND', null], ['SWEET_LOWLAND', '15']])->assertOk();

        $this->assertSame(['UPLAND', 'SWEET_LOWLAND'], array_column($this->current(), 'environment'));
        $this->assertSame([null, '15.00'], array_column($this->current(), 'area_ha'));

        $this->save([])->assertOk()->assertExactJson([]);
        $this->assertSame([], $this->current());
        $this->assertDatabaseCount('paddock_environments', 0);
    }

    public function test_saving_one_paddock_leaves_the_others_alone(): void
    {
        $sur = $this->paddock('Sur');
        $this->save([['UPLAND', '100']], $sur)->assertOk();
        $this->save([['LOWLAND', null]])->assertOk();
        $this->save([])->assertOk();

        $this->assertSame(['UPLAND'], array_column($this->current($sur), 'environment'));
    }

    public function test_more_hectares_than_the_paddock_has_are_kept_as_declared(): void
    {
        $this->save([['UPLAND', '80'], ['LOWLAND', '30']])->assertOk();

        $this->assertSame(['80.00', '30.00'], array_column($this->current(), 'area_ha'));
    }

    public function test_wrong_rows_are_refused_pointing_at_them_and_nothing_is_saved(): void
    {
        $this->save([['UPLAND', '10'], ['UPLAND', '20']])->assertStatus(422)->assertJsonPath('errors', ['environments.1.environment' => ['Loma está repetido.']]);
        foreach (['0', '-5', 'mucho', '0.001'] as $hectares) {
            $this->save([['UPLAND', '10'], ['MIDSLOPE', $hectares]])->assertStatus(422)->assertJsonValidationErrors(['environments.1.area_ha']);
        }
        $this->save([['SWAMP', '10']])->assertStatus(422)->assertJsonValidationErrors(['environments.0.environment']);
        $this->api('PUT', "/paddocks/{$this->oeste->id}/environments")->assertStatus(422)->assertJsonValidationErrors(['environments']);

        $this->assertDatabaseCount('paddock_environments', 0);
    }

    public function test_pens_and_archived_paddocks_are_refused(): void
    {
        $this->save([['UPLAND', null]], $this->paddock('Encierre', 'PEN'))->assertStatus(422)->assertJsonValidationErrors(['environments']);
        $this->save([['UPLAND', null]], $this->paddock('Viejo', active: false))->assertStatus(422)->assertJsonValidationErrors(['environments']);
    }

    public function test_a_paddock_turned_into_a_pen_hides_its_land_and_shows_it_again_when_turned_back(): void
    {
        $this->save([['UPLAND', '60']])->assertOk();

        $this->oeste->update(['kind' => 'PEN']);
        $this->assertSame([], $this->current());

        $this->oeste->update(['kind' => 'PASTURE']);
        $this->assertSame(['UPLAND'], array_column($this->current(), 'environment'));
    }

    public function test_another_companys_paddock_is_out_of_reach(): void
    {
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $theirs = DB::table('paddocks')->insertGetId(['company_id' => $other->id, 'name' => 'Ajeno', 'kind' => 'PASTURE', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->api('PUT', "/paddocks/{$theirs}/environments", ['environments' => [['environment' => 'UPLAND']]])->assertNotFound();
        $this->assertDatabaseCount('paddock_environments', 0);
    }

    public function test_the_foreman_declares_them_and_whoever_has_no_access_to_the_batches_does_not(): void
    {
        $this->actAs(SystemRole::FOREMAN);
        $this->save([['UPLAND', null]])->assertOk();

        $this->actAs(SystemRole::VETERINARIAN);
        $this->save([['LOWLAND', null]])->assertForbidden();
        $this->assertDatabaseHas('paddock_environments', ['paddock_id' => $this->oeste->id, 'environment' => 'UPLAND']);
    }

    public function test_the_migration_can_be_undone(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_23_000001_create_paddock_environments_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('paddock_environments'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('paddock_environments'));
    }

    /** @param list<array{0: string, 1: ?string}> $rows */
    private function save(array $rows, ?Paddock $paddock = null): TestResponse
    {
        return $this->api('PUT', '/paddocks/' . ($paddock ?? $this->oeste)->id . '/environments', [
            'environments' => array_map(static fn (array $row): array => ['environment' => $row[0], 'area_ha' => $row[1]], $rows),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function current(?Paddock $paddock = null): array
    {
        $rows = $this->api('GET', '/paddocks/occupancy')->assertOk()->json('paddocks');

        return collect($rows)->firstWhere('id', ($paddock ?? $this->oeste)->id)['environments'];
    }
}
