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
 * Clean breeding cows for walking the whole calving cycle through ORDERS with past dates:
 * service order from 2025-11-01, tacto, birth order and weaning order up to 2026-11.
 *
 *  - "Ciclo Órdenes 2025" (Cría, operational, pasture): ORD-V-01..12, adult cows (8 teeth,
 *    bought: no lineage, so no birth date), in the batch since 2025-09-01, weighed that day,
 *    with no gestation, service or calf.
 *  - The bulls are the establishment's (Torada): they already carry their sanitary history.
 *
 * Creates only what is missing: once the cycle has been run on these cows, re-seeding leaves
 * their batch, state and weighings untouched.
 *     php artisan tenants:seed --class=OrderCycleTestCowsSeeder
 */
class OrderCycleTestCowsSeeder extends Seeder
{
    private const BATCH_NAME = 'Ciclo Órdenes 2025';

    private const TAG_PREFIX = 'ORD-V-';

    private const COWS = 12;

    private const ENTRY_DATE = '2025-09-01';

    public function run(): void
    {
        $company = Company::first();

        if (!$company) {
            $this->command?->warn('OrderCycleTestCowsSeeder: no hay compañía cargada. Se omite.');

            return;
        }

        $companyId = (int) $company->id;
        [$batchId, $created] = DB::transaction(function () use ($companyId): array {
            $batchId = $this->resolveBatch($companyId);

            return [$batchId, $this->seedCows($companyId, $batchId)];
        });

        if ($created !== []) {
            app(BatchWeightService::class)->recalculateBatchWeight(
                $batchId,
                BatchWeightCause::CONTROL,
                new \DateTimeImmutable(self::ENTRY_DATE),
                WeighingTypeCode::CONTROL
            );
        }

        $this->command?->info(sprintf(
            'OrderCycleTestCowsSeeder: lote "%s" (id %d), %d vacas nuevas.',
            self::BATCH_NAME,
            $batchId,
            count($created)
        ));
    }

    private function resolveBatch(int $companyId): int
    {
        $existing = DB::table('batches')
            ->where('company_id', $companyId)
            ->where('name', self::BATCH_NAME)
            ->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('batches')->insertGetId([
            'company_id' => $companyId,
            'name' => self::BATCH_NAME,
            'farm_id' => null,
            'observaciones' => 'Lote propio de prueba: vacas limpias para recorrer servicio, tacto, parición y destete por órdenes.',
            'activity_id' => DB::table('activities')->where('code', 'CRIA')->value('id'),
            'batch_type_id' => DB::table('batch_types')->where('code', 'OPERATIONAL')->value('id'),
            'is_confined' => false,
            'knows_to_eat' => false,
            'is_active' => true,
            'is_system' => false,
            'created_at' => self::ENTRY_DATE . ' 08:00:00',
            'updated_at' => now(),
        ]);
    }

    /**
     * @return list<int> Ids of the cows created in this run.
     */
    private function seedCows(int $companyId, int $batchId): array
    {
        $cowCategoryId = DB::table('animal_categories')->where('code', 'VACA')->value('id');
        $herdSubcategoryId = DB::table('animal_subcategories')->where('code', 'RODEO_GENERAL')->value('id');
        $breedId = DB::table('breeds')->where('name', 'Hereford')->value('id')
            ?? DB::table('breeds')->orderBy('id')->value('id');
        $created = [];

        for ($n = 1; $n <= self::COWS; $n++) {
            $tag = self::TAG_PREFIX . str_pad((string) $n, 2, '0', STR_PAD_LEFT);

            if (DB::table('caravans')->where('company_id', $companyId)->where('identification', $tag)->exists()) {
                continue;
            }

            $caravanId = (int) DB::table('caravans')->insertGetId([
                'company_id' => $companyId,
                'batch_id' => $batchId,
                'batch_assigned_at' => self::ENTRY_DATE . ' 08:00:00',
                'identification' => $tag,
                'tagged_at' => self::ENTRY_DATE,
                'category_id' => $cowCategoryId,
                'subcategory_id' => $herdSubcategoryId,
                'breed_id' => $breedId,
                'sex' => 'H',
                'teeth' => 8,
                'is_breeding_eligible' => true,
                'entry_date' => self::ENTRY_DATE,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('caravan_weights')->insert([
                'caravan_id' => $caravanId,
                'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::CONTROL),
                'weight' => 410.0 + ($n * 4.5),
                'weighing_date' => self::ENTRY_DATE,
                'method' => 'INDIVIDUAL',
                'shrunk_condition' => 'FULL_WEIGHT',
                'source' => 'MANUAL',
                'current' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $created[] = $caravanId;
        }

        return $created;
    }
}
