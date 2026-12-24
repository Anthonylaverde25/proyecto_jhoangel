<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Application\UseCases\Companies\BootstrapCompanyForagesUseCase;
use App\Core\Catalogs\BaseForageCatalog;
use App\Core\Enums\ForageLifeCycle;
use App\Models\Company;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The forages every company starts with, split into annual and perennial, and the guards of the
 * tables that keep what each paddock had.
 */
class ForageCatalogTest extends PaddockTestCase
{
    private const SEEDINGS = [
        '2026_12_22_000004_seed_base_forages_for_existing_companies',
        '2026_12_24_000001_add_native_forages_to_existing_companies',
    ];

    public function test_a_new_company_starts_with_its_annual_and_perennial_forages(): void
    {
        $company = Company::create(['name' => 'Campo Nuevo Test']);

        $this->assertSame(16, $this->forages($company->id)->where('life_cycle', 'ANNUAL')->where('is_active', true)->count());
        $this->assertSame(38, $this->forages($company->id)->where('life_cycle', 'PERENNIAL')->where('is_active', true)->count());
        $this->assertSame(6, $this->forages($company->id)->where('life_cycle', 'ANNUAL')->where('is_active', false)->count());
        $this->assertSame(8, $this->forages($company->id)->where('life_cycle', 'PERENNIAL')->where('is_active', false)->count());
    }

    public function test_biennials_count_as_perennial(): void
    {
        $lifeCycles = $this->forages($this->company->id)->pluck('life_cycle', 'code');

        $this->assertSame('PERENNIAL', $lifeCycles['YELLOW_SWEET_CLOVER']);
        $this->assertSame('PERENNIAL', $lifeCycles['RED_CLOVER']);
        $this->assertSame('ANNUAL', $lifeCycles['WHITE_OAT']);
        $this->assertStringContainsString('bianuales', ForageLifeCycle::PERENNIAL->description());
    }

    public function test_the_migrations_give_an_existing_company_the_same_forages_as_the_catalog(): void
    {
        $seeded = $this->content($this->company->id);
        $this->forages($this->company->id)->delete();

        foreach ([...self::SEEDINGS, ...self::SEEDINGS] as $file) {
            $this->migration($file)->up();
        }

        $expected = array_map(static fn (array $forage): array => [
            $forage['code'], $forage['name'], $forage['scientific_name'],
            $forage['family']->value, $forage['life_cycle']->value, $forage['is_active'],
        ], (new BaseForageCatalog())->forages());

        $this->assertSame($expected, $this->content($this->company->id));
        $this->assertSame($expected, $seeded);
    }

    public function test_rolling_the_seed_back_keeps_the_forages_in_use(): void
    {
        $this->plant($this->cover($this->paddock('Potrero Sur')->id, 'FORAGE', '2026-03-10', null), $this->forageId('WHITE_OAT'), null);

        $this->plant($this->cover($this->paddock('Potrero Bajo')->id, 'NATURAL', null, null), $this->forageId('DALLISGRASS'), null);

        foreach (array_reverse(self::SEEDINGS) as $file) {
            $this->migration($file)->down();
        }

        $this->assertSame(['WHITE_OAT', 'DALLISGRASS'], $this->forages($this->company->id)->orderBy('id')->pluck('code')->all());
    }

    public function test_a_native_grass_the_company_added_by_hand_stays_as_its_own(): void
    {
        $this->forages($this->company->id)->where('code', 'DALLISGRASS')->update(['code' => null, 'is_active' => false]);

        $this->migration(self::SEEDINGS[1])->up();

        $own = $this->forages($this->company->id)->where('name', 'Pasto miel')->get();
        $this->assertCount(1, $own);
        $this->assertSame([null, false], [$own[0]->code, (bool) $own[0]->is_active]);
    }

    public function test_running_it_again_neither_duplicates_nor_overwrites(): void
    {
        $this->forages($this->company->id)->where('code', 'RESCUEGRASS')
            ->update(['name' => 'Cebadilla del campo', 'life_cycle' => 'PERENNIAL', 'is_active' => false]);

        $this->bootstrap();

        $this->assertSame(68, $this->forages($this->company->id)->count());
        $edited = $this->forages($this->company->id)->where('code', 'RESCUEGRASS')->first();
        $this->assertSame(['Cebadilla del campo', 'PERENNIAL', false], [$edited->name, $edited->life_cycle, (bool) $edited->is_active]);
    }

    public function test_a_forage_the_company_already_named_is_not_added_twice(): void
    {
        $this->forages($this->company->id)->where('code', 'FOXTAIL_MILLET')->update(['code' => null]);

        $this->bootstrap();

        $this->assertSame(1, $this->forages($this->company->id)->where('name', 'Moha')->count());
        $this->assertSame(68, $this->forages($this->company->id)->count());
    }

    public function test_one_oat_sowing_is_grazed_first_and_harvested_afterwards(): void
    {
        $paddock = $this->paddock('Potrero Sur')->id;
        $oat = $this->forageId('WHITE_OAT');

        $grazed = $this->cover($paddock, 'FORAGE', '2026-03-10', '2026-07-15');
        $harvest = $this->cover($paddock, 'CROP', '2026-07-15', null);
        $this->plant($grazed, $oat, '2026-03-10');
        $this->plant($harvest, $oat, '2026-03-10');

        $this->assertSame(2, DB::table('paddock_cover_forages')->where('forage_id', $oat)->where('sown_on', '2026-03-10')->count());
        $this->assertSame('CROP', DB::table('paddock_forage_covers')->where('paddock_id', $paddock)->whereNull('ended_on')->value('land_use'));
    }

    public function test_the_database_refuses_a_second_open_cover_of_the_same_paddock(): void
    {
        $paddock = $this->paddock('Potrero Sur')->id;
        $this->cover($paddock, 'NATURAL', null, null);

        $this->expectException(QueryException::class);
        $this->cover($paddock, 'FORAGE', '2026-03-10', null);
    }

    public function test_the_database_refuses_a_forage_of_another_company(): void
    {
        $other = Company::create(['name' => 'Campo Ajeno Test']);
        $cover = $this->cover($this->paddock('Potrero Sur')->id, 'FORAGE', '2026-03-10', null);

        $this->expectException(QueryException::class);
        $this->plant($cover, (int) $this->forages($other->id)->where('code', 'WHITE_OAT')->value('id'), null);
    }

    public function test_the_database_refuses_deleting_a_forage_in_use(): void
    {
        $oat = $this->forageId('WHITE_OAT');
        $this->plant($this->cover($this->paddock('Potrero Sur')->id, 'FORAGE', '2026-03-10', null), $oat, null);

        $this->expectException(QueryException::class);
        DB::table('forages')->where('id', $oat)->delete();
    }

    private function migration(string $file): Migration
    {
        return require database_path("migrations/tenant/{$file}.php");
    }

    private function bootstrap(): void
    {
        app(BootstrapCompanyForagesUseCase::class)((int) $this->company->id);
    }

    private function forages(int $companyId): Builder
    {
        return DB::table('forages')->where('company_id', $companyId);
    }

    /** @return list<array{0:string,1:string,2:string,3:string,4:string,5:bool}> */
    private function content(int $companyId): array
    {
        return $this->forages($companyId)->orderBy('id')->get()->map(static fn (object $row): array => [
            $row->code, $row->name, $row->scientific_name, $row->family, $row->life_cycle, (bool) $row->is_active,
        ])->all();
    }

    private function forageId(string $code): int
    {
        return (int) $this->forages($this->company->id)->where('code', $code)->value('id');
    }

    private function cover(int $paddockId, string $landUse, ?string $startedOn, ?string $endedOn): int
    {
        return DB::table('paddock_forage_covers')->insertGetId([
            'company_id' => $this->company->id, 'paddock_id' => $paddockId, 'land_use' => $landUse,
            'started_on' => $startedOn, 'ended_on' => $endedOn,
        ]);
    }

    private function plant(int $coverId, int $forageId, ?string $sownOn): void
    {
        DB::table('paddock_cover_forages')->insert([
            'company_id' => $this->company->id, 'paddock_forage_cover_id' => $coverId,
            'forage_id' => $forageId, 'sown_on' => $sownOn,
        ]);
    }
}
