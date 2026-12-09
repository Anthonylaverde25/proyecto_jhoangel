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
 * Paddocks of the field and where each batch grazes (Fase 1 of Potreros), the base of the Fase 2
 * scenario (08_simulacion_servicio_en_potrero.md):
 *  - Potrero Sur (120 ha): Vientres 1 (V-001..030, empty cows) and Vientres 2 (Q-001..018,
 *    empty heifers), both for the last 20 days.
 *  - Potrero Este (80 ha): the Torada, for the last 30 days.
 *  - Potrero Norte (100 ha): resting for 20 days; Vientres 1 was there the month before.
 *  - Corral de encierre: a pen, never used.
 *
 * Creates only what is missing: a batch that already has a paddock history is left as it is.
 *     php artisan tenants:seed --class=PaddockScenarioSeeder
 */
class PaddockScenarioSeeder extends Seeder
{
    private const PADDOCKS = [
        ['name' => 'Potrero Sur', 'kind' => 'PASTURE', 'area_ha' => 120],
        ['name' => 'Potrero Este', 'kind' => 'PASTURE', 'area_ha' => 80],
        ['name' => 'Potrero Norte', 'kind' => 'PASTURE', 'area_ha' => 100],
        ['name' => 'Corral de encierre', 'kind' => 'PEN', 'area_ha' => null],
    ];

    public function run(): void
    {
        $company = Company::first();
        if (!$company) {
            $this->command?->warn('PaddockScenarioSeeder: no hay compañía cargada. Se omite.');

            return;
        }

        $companyId = (int) $company->id;
        $today = now()->startOfDay();
        $paddocks = [];
        foreach (self::PADDOCKS as $paddock) {
            $paddocks[$paddock['name']] = $this->paddock($companyId, $paddock);
        }

        $vientres1 = $this->batchWithAnimals($companyId, 'Vientres 1', 'V-', 30, 'VACA', 8, 430.0, $today->copy()->subDays(60)->toDateString());
        $vientres2 = $this->batchWithAnimals($companyId, 'Vientres 2', 'Q-', 18, 'VAQUILLONA', 4, 330.0, $today->copy()->subDays(60)->toDateString());
        $torada = DB::table('batches')->where('company_id', $companyId)->where('name', 'Torada')->value('id');

        $twentyDaysAgo = $today->copy()->subDays(20)->toDateString();
        // Vientres 1 grazed the Norte the month before: the Norte rests since it left.
        $this->stays($companyId, (int) $vientres1, [
            [$paddocks['Potrero Norte'], $today->copy()->subDays(50)->toDateString(), $twentyDaysAgo],
            [$paddocks['Potrero Sur'], $twentyDaysAgo, null],
        ]);
        $this->stays($companyId, (int) $vientres2, [[$paddocks['Potrero Sur'], $twentyDaysAgo, null]]);
        if ($torada !== null) {
            $this->stays($companyId, (int) $torada, [[$paddocks['Potrero Este'], $today->copy()->subDays(30)->toDateString(), null]]);
        }

        $this->command?->info('PaddockScenarioSeeder: Sur (Vientres 1 y 2), Este (Torada), Norte en descanso, Corral de encierre.');
    }

    /** @param array{name: string, kind: string, area_ha: int|null} $paddock */
    private function paddock(int $companyId, array $paddock): int
    {
        $existing = DB::table('paddocks')->where('company_id', $companyId)->whereRaw('LOWER(name) = ?', [mb_strtolower($paddock['name'])])->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('paddocks')->insertGetId([
            'company_id' => $companyId,
            'name' => $paddock['name'],
            'kind' => $paddock['kind'],
            'area_ha' => $paddock['area_ha'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function batchWithAnimals(int $companyId, string $name, string $prefix, int $count, string $category, int $teeth, float $baseKg, string $since): int
    {
        $batchId = DB::table('batches')->where('company_id', $companyId)->where('name', $name)->value('id');
        if ($batchId === null) {
            $batchId = DB::table('batches')->insertGetId([
                'company_id' => $companyId,
                'name' => $name,
                'observaciones' => 'Lote de prueba del escenario de potreros.',
                'activity_id' => DB::table('activities')->where('code', 'CRIA')->value('id'),
                'batch_type_id' => DB::table('batch_types')->where('code', 'OPERATIONAL')->value('id'),
                'is_confined' => false,
                'is_active' => true,
                'is_system' => false,
                'created_at' => $since . ' 08:00:00',
                'updated_at' => now(),
            ]);
        }

        $categoryId = DB::table('animal_categories')->where('code', $category)->value('id');
        $breedId = DB::table('breeds')->where('name', 'Aberdeen Angus')->value('id') ?? DB::table('breeds')->orderBy('id')->value('id');
        $created = 0;
        for ($n = 1; $n <= $count; $n++) {
            $tag = $prefix . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
            if (DB::table('caravans')->where('company_id', $companyId)->where('identification', $tag)->exists()) {
                continue;
            }

            $caravanId = (int) DB::table('caravans')->insertGetId([
                'company_id' => $companyId,
                'batch_id' => $batchId,
                'batch_assigned_at' => $since . ' 08:00:00',
                'identification' => $tag,
                'tagged_at' => $since,
                'category_id' => $categoryId,
                'breed_id' => $breedId,
                'sex' => 'H',
                'teeth' => $teeth,
                'is_breeding_eligible' => true,
                'entry_date' => $since,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('caravan_weights')->insert([
                'caravan_id' => $caravanId,
                'weighing_type_id' => WeighingType::idOf(WeighingTypeCode::CONTROL),
                'weight' => $baseKg + ($n * 3.0),
                'weighing_date' => $since,
                'method' => 'INDIVIDUAL',
                'shrunk_condition' => 'FULL_WEIGHT',
                'source' => 'MANUAL',
                'current' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created++;
        }

        if ($created > 0) {
            app(BatchWeightService::class)->recalculateBatchWeight((int) $batchId, BatchWeightCause::CONTROL, new \DateTimeImmutable($since), WeighingTypeCode::CONTROL);
        }

        return (int) $batchId;
    }

    /**
     * The paddock history of a batch, oldest first; written only when the batch has none.
     *
     * @param list<array{0: int, 1: string, 2: string|null}> $stays paddock id, entered on, left on
     */
    private function stays(int $companyId, int $batchId, array $stays): void
    {
        if (DB::table('batch_paddock_stays')->where('batch_id', $batchId)->exists()) {
            return;
        }

        foreach ($stays as [$paddockId, $enteredOn, $leftOn]) {
            DB::table('batch_paddock_stays')->insert([
                'company_id' => $companyId,
                'batch_id' => $batchId,
                'paddock_id' => $paddockId,
                'entered_on' => $enteredOn,
                'left_on' => $leftOn,
                'source' => 'MANUAL',
                'exit_source' => $leftOn !== null ? 'MOVED' : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
