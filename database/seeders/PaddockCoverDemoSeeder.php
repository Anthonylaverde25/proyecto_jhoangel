<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\UseCases\Paddocks\RegisterPaddockCoverUseCase;
use App\Core\Enums\PaddockKind;
use App\Core\Enums\PaddockLandUse;
use App\Core\ValueObjects\CoverForage;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * What the seeded paddocks are used for and which plants they have, with dates of the Balcarce area,
 * where they are drawn. Between both companies every use has a paddock, and each one shows a case:
 *
 *  - Potrero Norte: a pasture of two perennials, on what was a crop before.
 *  - Potrero Sur: a perennial pasture with nothing known before it.
 *  - Potrero Este: a summer annual over a winter one, both grazed.
 *  - Potrero Oeste: a standing crop (moving a batch there warns), with crop and stubble behind it.
 *  - Potrero Chico: the stubble of a crop just harvested, same plant and sowing.
 *  - Potrero Bajo: natural grassland with one plant noted and no known start.
 *  - Potrero Único (secondary company): natural grassland without plants.
 *  - La Avena (secondary company): the same sowing grazed first and then left for grain.
 *
 * Batches never stand on a crop, and the pens have no use. It adds the paddocks that are missing, so it
 * can run alone on a tenant already in use; a paddock with any use, or archived, is left as it is:
 *     php artisan tenants:seed --class=PaddockCoverDemoSeeder
 *     php artisan tenants:seed --class=PaddockBoundaryDemoSeeder
 */
class PaddockCoverDemoSeeder extends Seeder
{
    /** Paddocks this seeder adds, all empty: name => hectares */
    public const MAIN_PADDOCKS = ['Potrero Oeste' => 90, 'Potrero Chico' => 40, 'Potrero Bajo' => 60];
    public const SECONDARY_PADDOCKS = ['La Avena' => 40];

    /** paddock => [[use, day it started or null, [forage code => day it was sown or null]], …], oldest first */
    private const MAIN_COVERS = [
        'Potrero Norte' => [
            [PaddockLandUse::CROP, '2023-11-05', ['SOYBEAN' => '2023-11-05']],
            [PaddockLandUse::FORAGE, '2024-03-20', ['TALL_FESCUE' => '2024-03-20', 'WHITE_CLOVER' => '2024-03-20']],
        ],
        'Potrero Sur' => [
            [PaddockLandUse::FORAGE, '2025-03-25', ['ALFALFA' => '2025-03-25', 'ORCHARDGRASS' => '2025-03-25']],
        ],
        'Potrero Este' => [
            [PaddockLandUse::FORAGE, '2026-03-10', ['WHITE_OAT' => '2026-03-10', 'HAIRY_VETCH' => '2026-03-10']],
            [PaddockLandUse::FORAGE, '2026-12-05', ['FORAGE_SORGHUM' => '2026-12-05']],
        ],
        'Potrero Oeste' => [
            [PaddockLandUse::CROP, '2025-11-15', ['SOYBEAN' => '2025-11-15']],
            [PaddockLandUse::STUBBLE, '2026-04-20', ['SOYBEAN' => '2025-11-15']],
            [PaddockLandUse::CROP, '2026-10-20', ['MAIZE' => '2026-10-20']],
        ],
        'Potrero Chico' => [
            [PaddockLandUse::CROP, '2026-07-05', ['FORAGE_BARLEY' => '2026-07-05']],
            [PaddockLandUse::STUBBLE, '2026-12-12', ['FORAGE_BARLEY' => '2026-07-05']],
        ],
        'Potrero Bajo' => [
            [PaddockLandUse::NATURAL, null, ['NARROWLEAF_TREFOIL' => null]],
        ],
    ];

    private const SECONDARY_COVERS = [
        'Potrero Único' => [
            [PaddockLandUse::NATURAL, null, []],
        ],
        'La Avena' => [
            [PaddockLandUse::FORAGE, '2026-03-10', ['WHITE_OAT' => '2026-03-10']],
            [PaddockLandUse::CROP, '2026-08-15', ['WHITE_OAT' => '2026-03-10']],
        ],
    ];

    public function run(RegisterPaddockCoverUseCase $register): void
    {
        $main = Company::query()->orderBy('id')->first();
        $secondary = Company::query()->where('name', SecondaryCompanyLivestockSeeder::COMPANY_NAME)->first();

        if ($main !== null) {
            $this->seedCompany((int) $main->id, self::MAIN_PADDOCKS, self::MAIN_COVERS, $register);
        }
        if ($secondary !== null) {
            $this->seedCompany((int) $secondary->id, self::SECONDARY_PADDOCKS, self::SECONDARY_COVERS, $register);
        }
    }

    /**
     * @param array<string, int> $paddocks
     * @param array<string, list<array{0:PaddockLandUse,1:?string,2:array<string, ?string>}>> $covers
     */
    private function seedCompany(int $companyId, array $paddocks, array $covers, RegisterPaddockCoverUseCase $register): void
    {
        foreach ($paddocks as $name => $hectares) {
            DB::table('paddocks')->insertOrIgnore([
                'company_id' => $companyId,
                'name' => $name,
                'kind' => PaddockKind::PASTURE->value,
                'area_ha' => $hectares,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $forages = DB::table('forages')->where('company_id', $companyId)->pluck('id', 'code')->all();

        foreach ($covers as $name => $history) {
            $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', $name)
                ->where('kind', PaddockKind::PASTURE->value)->where('is_active', true)->value('id');
            if ($paddockId === null || DB::table('paddock_forage_covers')->where('paddock_id', $paddockId)->exists()) {
                continue;
            }

            // All or none of a paddock's history: a half-written one would be taken as already loaded.
            DB::transaction(function () use ($history, $forages, $paddockId, $companyId, $register): void {
                foreach ($history as [$use, $startedOn, $sowings]) {
                    $plants = [];
                    foreach ($sowings as $code => $sownOn) {
                        $plants[] = new CoverForage((int) $forages[$code], $sownOn);
                    }
                    // Each use closes the one before it, as on the screen.
                    $register((int) $paddockId, $companyId, $use, $startedOn, null, null, $plants, null);
                }
            });
        }
    }
}
