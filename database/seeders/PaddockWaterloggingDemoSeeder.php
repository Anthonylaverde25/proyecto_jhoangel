<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\UseCases\Paddocks\SavePaddockWaterloggingUseCase;
use App\Core\Enums\PaddockKind;
use App\Core\Enums\WaterloggingExtent;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The water of two paddocks of the main company, dated from today:
 *
 *  - Potrero Bajo: low land that was under water twice and is again, 25 of its 60 ha.
 *  - Potrero Oeste: once, all of it, already dry.
 *
 * The others were never recorded. A paddock with any record, or archived, is left as it is, so it can
 * run alone on a tenant already in use:
 *     php artisan tenants:seed --class=PaddockWaterloggingDemoSeeder
 */
class PaddockWaterloggingDemoSeeder extends Seeder
{
    /** paddock => [[extent, first day with water, first day without it or null, hectares or null], …], in days ago */
    public const WATERLOGGINGS = [
        'Potrero Bajo' => [
            [WaterloggingExtent::TOTAL, 560, 537, null],
            [WaterloggingExtent::PARTIAL, 200, 183, '30'],
            [WaterloggingExtent::PARTIAL, 12, null, '25'],
        ],
        'Potrero Oeste' => [
            [WaterloggingExtent::TOTAL, 555, 546, null],
        ],
    ];

    public function run(SavePaddockWaterloggingUseCase $save): void
    {
        $companyId = Company::query()->orderBy('id')->value('id');
        if ($companyId === null) {
            return;
        }

        foreach (self::WATERLOGGINGS as $name => $rows) {
            $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', $name)
                ->where('kind', PaddockKind::PASTURE->value)->where('is_active', true)->value('id');
            if ($paddockId === null || DB::table('paddock_waterloggings')->where('paddock_id', $paddockId)->exists()) {
                continue;
            }

            foreach ($rows as [$extent, $from, $to, $hectares]) {
                $save(
                    (int) $paddockId,
                    null,
                    (int) $companyId,
                    $extent,
                    now()->subDays($from)->toDateString(),
                    $to === null ? null : now()->subDays($to)->toDateString(),
                    $hectares,
                    null,
                    null,
                );
            }
        }
    }
}
