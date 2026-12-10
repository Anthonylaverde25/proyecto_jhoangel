<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Services\BatchWeightService;
use App\Models\Company;
use App\Models\WeighingType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The sanitary examples that do not fit in the small base rodeo: the thirty TR bulls of
 * BullHealthSeeder (15 fit, 15 unfit or in treatment, a year of evaluations and laboratory rows,
 * the TOR-01 simulations read TR-001..012) and eight bulls the extraction acts are written on, in
 * their four states. TR-001..004 already rest in the Torada; the rest go to their own batch.
 *
 * Runs first in TestScenariosSeeder: BullHealthSeeder rewrites the sanitary history of every bull.
 *     php artisan tenants:seed --class=SanitaryBullsScenarioSeeder
 */
final class SanitaryBullsScenarioSeeder extends Seeder
{
    public const ACT_BULL_PREFIX = 'SAN-TORO-';
    public const BATCH_NAME = 'Toros Sanitarios (TEST)';

    private const ACT_BULLS = 8;

    public function run(): void
    {
        $company = Company::query()->orderBy('id')->first();
        if ($company === null) {
            $this->command?->warn('SanitaryBullsScenarioSeeder: no hay compañía cargada. Se omite.');

            return;
        }

        $companyId = (int) $company->id;

        $this->call([BullHealthSeeder::class, DiagnosticProtocolSeeder::class]);

        $batchId = $this->batch($companyId);
        $this->actBulls($companyId, $batchId);
        $placed = $this->gatherLooseBulls($companyId, $batchId);

        $this->call([ExtractionActSeeder::class, BullAptitudeRecalculationSeeder::class]);

        if ($placed > 0) {
            app(BatchWeightService::class)->recalculateBatchWeight($batchId, BatchWeightCause::CONTROL, new \DateTimeImmutable('today'), WeighingTypeCode::CONTROL);
        }

        $this->command?->info(sprintf('SanitaryBullsScenarioSeeder: %d toros en "%s".', $placed, self::BATCH_NAME));
    }

    private function batch(int $companyId): int
    {
        $existing = DB::table('batches')->where('company_id', $companyId)->where('name', self::BATCH_NAME)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('batches')->insertGetId([
            'company_id' => $companyId,
            'name' => self::BATCH_NAME,
            'farm_id' => null,
            'observaciones' => 'Ejemplos sanitarios: toros TR-005..030 con su historia y los toros de las actas de extracción.',
            'activity_id' => DB::table('activities')->where('code', 'CRIA')->value('id'),
            'batch_type_id' => DB::table('batch_types')->where('code', 'OPERATIONAL')->value('id'),
            'is_confined' => false,
            'is_active' => true,
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The bulls the extraction acts are written on: no sanitary record of their own before them. */
    private function actBulls(int $companyId, int $batchId): void
    {
        $toro = DB::table('animal_categories')->where('code', 'TORO')->value('id');

        for ($n = 1; $n <= self::ACT_BULLS; $n++) {
            $tag = self::ACT_BULL_PREFIX . str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            if (DB::table('caravans')->where('company_id', $companyId)->where('identification', $tag)->exists()) {
                continue;
            }

            DB::table('caravans')->insert([
                'company_id' => $companyId,
                'batch_id' => $batchId,
                'batch_assigned_at' => now(),
                'identification' => $tag,
                'category_id' => $toro,
                'sex' => 'M',
                'teeth' => 6,
                'is_breeding_eligible' => true,
                'entry_date' => now()->subYear()->toDateString(),
                'entry_weight' => 740.0 + $n * 5,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** Every bull without a batch (the TR bulls just created) goes to the scenario's batch, weighed. */
    private function gatherLooseBulls(int $companyId, int $batchId): int
    {
        $toro = DB::table('animal_categories')->where('code', 'TORO')->value('id');
        DB::table('caravans')
            ->where('company_id', $companyId)
            ->whereNull('batch_id')
            ->where('category_id', $toro)
            ->update(['batch_id' => $batchId, 'batch_assigned_at' => now(), 'updated_at' => now()]);

        $unweighed = DB::table('caravans')
            ->where('batch_id', $batchId)
            ->whereNotExists(fn ($weight) => $weight->selectRaw('1')->from('caravan_weights')
                ->whereColumn('caravan_weights.caravan_id', 'caravans.id')
                ->where('caravan_weights.current', true))
            ->get(['id', 'entry_weight']);

        foreach ($unweighed as $bull) {
            DB::table('caravan_weights')->insert([
                'caravan_id' => $bull->id,
                'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::CONTROL),
                'weight' => (float) ($bull->entry_weight ?? 720.0),
                'weighing_date' => now()->toDateString(),
                'method' => 'INDIVIDUAL',
                'shrunk_condition' => 'FULL_WEIGHT',
                'source' => 'MANUAL',
                'current' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return DB::table('caravans')->where('batch_id', $batchId)->count();
    }
}
