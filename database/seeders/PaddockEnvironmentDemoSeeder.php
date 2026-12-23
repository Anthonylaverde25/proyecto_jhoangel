<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\UseCases\Paddocks\SavePaddockEnvironmentsUseCase;
use App\Core\Enums\PaddockEnvironment;
use App\Core\Enums\PaddockKind;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The kinds of land of three paddocks of the main company, one case each:
 *
 *  - Potrero Sur: a single one without hectares, upland under its alfalfa.
 *  - Potrero Oeste: two that leave 10 of its 90 ha unclassified.
 *  - Potrero Bajo: both lowlands, adding up to its 60 ha.
 *
 * The others stay undeclared, which is a case too. A paddock with any kind of land, or archived, is
 * left as it is, so it can run alone on a tenant already in use:
 *     php artisan tenants:seed --class=PaddockEnvironmentDemoSeeder
 */
class PaddockEnvironmentDemoSeeder extends Seeder
{
    /** paddock => [[kind of land, hectares or null], …] */
    public const ENVIRONMENTS = [
        'Potrero Sur' => [[PaddockEnvironment::UPLAND, null]],
        'Potrero Oeste' => [[PaddockEnvironment::UPLAND, '60'], [PaddockEnvironment::MIDSLOPE, '20']],
        'Potrero Bajo' => [[PaddockEnvironment::SWEET_LOWLAND, '35'], [PaddockEnvironment::SALINE_LOWLAND, '25']],
    ];

    public function run(SavePaddockEnvironmentsUseCase $save): void
    {
        $companyId = Company::query()->orderBy('id')->value('id');
        if ($companyId === null) {
            return;
        }

        foreach (self::ENVIRONMENTS as $name => $environments) {
            $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', $name)
                ->where('kind', PaddockKind::PASTURE->value)->where('is_active', true)->value('id');
            if ($paddockId === null || DB::table('paddock_environments')->where('paddock_id', $paddockId)->exists()) {
                continue;
            }

            $save((int) $paddockId, (int) $companyId, array_map(
                static fn (array $row): array => ['environment' => $row[0], 'area_ha' => $row[1]],
                $environments,
            ), null);
        }
    }
}
