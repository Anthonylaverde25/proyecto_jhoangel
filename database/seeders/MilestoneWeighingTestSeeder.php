<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\UseCases\MilestoneWeighings\MilestoneWeighingOpener;
use App\Core\Enums\WeighingMilestone;
use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Models\CaravanLineage;
use App\Models\Company;
use App\Models\MilestoneWeighing;
use Illuminate\Database\Seeder;

/**
 * Calves born or weaned without weight, one per stage of the default scales (birth 1/2/3/5, weaning
 * 1/3/7/15 days), dated back from the day it runs: "Por pesar", the dashboard alert and the warning
 * the AI gives before a weighing (whether it counts as the birth or weaning weight, or stays a
 * control). PES-D-05 and PES-N-03 expired a few days ago (the AI warns it is a control); PES-D-06
 * expired long ago (a plain control, no warning). PES-D-03 carries a declared broken scale.
 *
 * Re-running it only adds the calves that are missing; it never re-dates one already loaded:
 *     php artisan tenants:seed --class=MilestoneWeighingTestSeeder
 */
final class MilestoneWeighingTestSeeder extends Seeder
{
    private const CALVING_BATCH = 'Cría Pesadas de Hito (TEST)';
    private const WEANING_BATCH = 'Destete Pesadas de Hito (TEST)';

    /** tag, sex, days since the weaning */
    private const WEANED = [
        ['PES-D-01', 'M', 0],
        ['PES-D-02', 'H', 2],
        ['PES-D-03', 'M', 5],
        ['PES-D-04', 'H', 11],
        ['PES-D-05', 'M', 20],
        ['PES-D-06', 'M', 40],
    ];

    /** tag, sex, days since the birth */
    private const BORN = [
        ['PES-N-01', 'M', 0],
        ['PES-N-02', 'H', 3],
        ['PES-N-03', 'M', 8],
        ['PES-N-04', 'H', 4],
    ];

    public function run(): void
    {
        $company = Company::first();
        if ($company === null) {
            $this->command?->warn('MilestoneWeighingTestSeeder: no hay compañía cargada. Se omite.');
            return;
        }
        $companyId = (int) $company->id;
        $categories = AnimalCategory::withoutGlobalScopes()->pluck('id', 'code');
        $calving = $this->batch($companyId, self::CALVING_BATCH, null, 'Vacas con crías nacidas sin pesar, para las pesadas de hito.');
        $weaning = $this->batch($companyId, self::WEANING_BATCH, 'WEANING', 'Terneros destetados sin pesar, para las pesadas de hito.');
        $opener = app(MilestoneWeighingOpener::class);
        $added = 0;

        // One mother per calf, in the calving batch.
        $calves = [...array_map(fn (array $c) => [...$c, WeighingMilestone::WEANING], self::WEANED), ...array_map(fn (array $c) => [...$c, WeighingMilestone::BIRTH], self::BORN)];
        foreach ($calves as $index => [$tag, $sex, $daysAgo, $milestone]) {
            $mother = Caravan::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'identification' => sprintf('PES-V-%02d', $index + 1)],
                ['batch_id' => $calving->id, 'sex' => 'H', 'category_id' => (int) $categories['VACA'], 'teeth' => 8, 'entry_weight' => 420.0],
            );

            $weaned = $milestone === WeighingMilestone::WEANING;
            $eventDate = now()->subDays($daysAgo)->toDateString();
            $calf = Caravan::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'identification' => $tag],
                [
                    'batch_id' => $weaned ? $weaning->id : $calving->id,
                    'sex' => $sex,
                    'category_id' => (int) ($categories[$sex === 'H' ? 'TERNERA' : 'TERNERO'] ?? $categories['TERNERO']),
                    'teeth' => 0,
                    'entry_weight' => null,
                ],
            );
            CaravanLineage::withoutGlobalScopes()->firstOrCreate(
                ['caravan_id' => $calf->id],
                [
                    'mother_id' => $mother->id,
                    'birth_date' => $weaned ? now()->subDays($daysAgo)->subMonths(7)->toDateString() : $eventDate,
                    'is_nursing' => !$weaned,
                ],
            );

            // A calf already in the scenario keeps its milestone as the flow left it.
            if (MilestoneWeighing::withoutGlobalScopes()->where('caravan_id', $calf->id)->exists()) {
                continue;
            }
            $opener(
                $companyId,
                $milestone,
                $eventDate,
                [(int) $calf->id => $tag],
                declaredIncident: $tag === 'PES-D-03' ? ['type' => 'SCALE_BROKEN', 'detail' => 'La celda de carga dejó de marcar.'] : null,
            );
            $added++;
        }

        foreach ([$calving, $weaning] as $batch) {
            $batch->update(['caravans_count' => Caravan::withoutGlobalScopes()->where('batch_id', $batch->id)->count()]);
        }

        $this->command?->info("MilestoneWeighingTestSeeder: {$added} pesadas de hito nuevas (PES-D-*, PES-N-*), " . count($calves) . ' en el escenario.');
    }

    private function batch(int $companyId, string $name, ?string $typeCode, string $notes): Batch
    {
        return Batch::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId, 'name' => $name],
            [
                'farm_id' => null,
                'activity_id' => Activity::withoutGlobalScopes()->where('code', 'CRIA')->value('id'),
                'batch_type_id' => $typeCode !== null ? BatchType::withoutGlobalScopes()->where('code', $typeCode)->value('id') : null,
                'is_active' => true,
                'is_system' => false,
                'observaciones' => $notes,
            ],
        );
    }
}
