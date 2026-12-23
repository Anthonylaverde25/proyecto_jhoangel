<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\UseCases\Paddocks\SavePaddockWaterTableReadingUseCase;
use App\Application\UseCases\Paddocks\SavePaddockWaterTableSalinityUseCase;
use App\Core\Enums\PaddockKind;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The water table of two paddocks of the main company, dated from today: its depth, one reading a month,
 * and its salinity, sampled now and then:
 *
 *  - Potrero Bajo: near the surface and rising; from medium to low salinity.
 *  - Potrero Oeste: deeper, going down; very salty.
 *
 * The others were never measured. An archived paddock is left as it is, and so are the depths or the
 * salinities of one that already has any, so it can run alone on a tenant already in use:
 *     php artisan tenants:seed --class=PaddockWaterTableDemoSeeder
 */
class PaddockWaterTableDemoSeeder extends Seeder
{
    /** paddock => [[days ago, metres down to the water, notes or null], …] */
    public const READINGS = [
        'Potrero Bajo' => [
            [108, '1.85', 'Primera medición'],
            [78, '2.00', null],
            [48, '1.60', null],
            [18, '1.20', 'Después de las lluvias'],
        ],
        'Potrero Oeste' => [
            [48, '3.10', null],
            [18, '3.25', null],
        ],
    ];

    /** paddock => [[days ago, dS/m, notes or null], …] */
    public const SALINITIES = [
        'Potrero Bajo' => [
            [258, '2.10', null],
            [47, '1.80', 'Laboratorio'],
        ],
        'Potrero Oeste' => [
            [47, '12.60', 'Laboratorio'],
        ],
    ];

    public function run(SavePaddockWaterTableReadingUseCase $saveDepth, SavePaddockWaterTableSalinityUseCase $saveSalinity): void
    {
        $companyId = Company::query()->orderBy('id')->value('id');
        if ($companyId === null) {
            return;
        }

        $this->load((int) $companyId, 'paddock_water_table_readings', self::READINGS, $saveDepth);
        $this->load((int) $companyId, 'paddock_water_table_salinities', self::SALINITIES, $saveSalinity);
    }

    /** @param array<string, list<array{int, string, ?string}>> $byPaddock */
    private function load(int $companyId, string $table, array $byPaddock, callable $save): void
    {
        foreach ($byPaddock as $name => $rows) {
            $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', $name)
                ->where('kind', PaddockKind::PASTURE->value)->where('is_active', true)->value('id');
            if ($paddockId === null || DB::table($table)->where('paddock_id', $paddockId)->exists()) {
                continue;
            }

            foreach ($rows as [$daysAgo, $value, $notes]) {
                $save((int) $paddockId, null, $companyId, now()->subDays($daysAgo)->toDateString(), $value, $notes, null);
            }
        }
    }
}
