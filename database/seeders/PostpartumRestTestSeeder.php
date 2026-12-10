<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\BullHealthEvaluation;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\Company;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Postpartum rest at the tacto: a natural service whose cows entered some with the 45 days of rest
 * after calving and some without it, already scanned, to see the comparison in the order's
 * diagnosis (screen, assistant, MCP, WhatsApp). Tags carry the DESC- prefix.
 *
 *  - "Descanso Rodeo Tacto" (Cría, operational) under SO-2026-951: service from 2026-08-01, bull
 *    DESC-TR-01 withdrawn on 2026-10-15 to "Descanso Torada", round on 2026-12-02 (after the
 *    suggested day, so the empties are final).
 *  - DESC-VC-01..14 calved between 2026-05-01 and 2026-06-06 (rest completed): 12 pregnant, 2 empty.
 *  - DESC-VC-15..20 calved between 2026-07-06 and 2026-07-25 (7 to 26 days at the start): 3
 *    pregnant, 2 empty, DESC-VC-20 still pending.
 *  - DESC-VQ-01..03 heifers, never calved: out of the comparison (2 pregnant, 1 empty).
 *
 *  - "Descanso Rodeo Listo" (Cría, operational), no service yet: DESC-LS-01..05 calved in August,
 *    DESC-LS-06..08 on 2026-11-10, 11-20 and 11-28. Asking "¿puedo largar el lunes 07/12?" answers
 *    that it can start (DESC-TR-01 is free and fit) and that 3 cows lack the rest, all rested from
 *    2027-01-12. The batch above answers that it cannot: SO-2026-951 is not closed.
 *
 * Expected line: rested 12 of 14 scanned pregnant (86 %), not rested 3 of 5 (60 %), small sample,
 * 3 heifers left out.
 *
 * Idempotent: every run deletes its order and puts each animal back.
 *     php artisan tenants:seed --class=PostpartumRestTestSeeder --tenants=dev_tenant
 */
class PostpartumRestTestSeeder extends Seeder
{
    private const ORDER_CODE = 'SO-2026-951';
    private const START = '2026-08-01';
    private const WITHDRAWAL = '2026-10-15';
    private const SCAN_DAY = '2026-12-02';

    /** Tag => [calving day, verdict]. */
    private const COWS = [
        'DESC-VC-01' => ['2026-05-01', 'PREGNANT'],
        'DESC-VC-02' => ['2026-05-03', 'PREGNANT'],
        'DESC-VC-03' => ['2026-05-06', 'PREGNANT'],
        'DESC-VC-04' => ['2026-05-09', 'PREGNANT'],
        'DESC-VC-05' => ['2026-05-12', 'PREGNANT'],
        'DESC-VC-06' => ['2026-05-15', 'PREGNANT'],
        'DESC-VC-07' => ['2026-05-18', 'PREGNANT'],
        'DESC-VC-08' => ['2026-05-21', 'PREGNANT'],
        'DESC-VC-09' => ['2026-05-24', 'PREGNANT'],
        'DESC-VC-10' => ['2026-05-27', 'PREGNANT'],
        'DESC-VC-11' => ['2026-05-30', 'PREGNANT'],
        'DESC-VC-12' => ['2026-06-02', 'PREGNANT'],
        'DESC-VC-13' => ['2026-06-04', 'EMPTY'],
        'DESC-VC-14' => ['2026-06-06', 'EMPTY'],
        'DESC-VC-15' => ['2026-07-06', 'PREGNANT'],
        'DESC-VC-16' => ['2026-07-10', 'PREGNANT'],
        'DESC-VC-17' => ['2026-07-14', 'PREGNANT'],
        'DESC-VC-18' => ['2026-07-18', 'EMPTY'],
        'DESC-VC-19' => ['2026-07-22', 'EMPTY'],
        'DESC-VC-20' => ['2026-07-25', 'UNCHECKED'],
    ];

    /** Tag => calving day: a batch ready to start a service. */
    private const READY = [
        'DESC-LS-01' => '2026-08-02',
        'DESC-LS-02' => '2026-08-08',
        'DESC-LS-03' => '2026-08-14',
        'DESC-LS-04' => '2026-08-20',
        'DESC-LS-05' => '2026-08-26',
        'DESC-LS-06' => '2026-11-10',
        'DESC-LS-07' => '2026-11-20',
        'DESC-LS-08' => '2026-11-28',
    ];

    /** Tag => verdict. */
    private const HEIFERS = [
        'DESC-VQ-01' => 'PREGNANT',
        'DESC-VQ-02' => 'PREGNANT',
        'DESC-VQ-03' => 'EMPTY',
    ];

    public function run(): void
    {
        $company = Company::first();
        if (!$company) {
            $this->command?->warn('PostpartumRestTestSeeder: no hay compañía cargada. Se omite.');

            return;
        }

        $companyId = (int) $company->id;
        $userId = User::query()->value('id');

        $rodeo = $this->batch($companyId, 'Descanso Rodeo Tacto');
        $paddock = $this->batch($companyId, 'Descanso Torada');
        $ready = $this->batch($companyId, 'Descanso Rodeo Listo');
        $this->reset([$rodeo->id, $paddock->id, $ready->id]);

        $rodeoGeneral = AnimalSubcategory::withoutGlobalScopes()->where('code', 'RODEO_GENERAL')->value('id');
        $bullId = $this->bull($companyId, $paddock);
        $orderId = $this->order($companyId, $userId, $rodeo);
        $roundId = $this->round($companyId, $orderId);

        DB::table('service_order_males')->insert([
            'company_id' => $companyId,
            'service_order_id' => $orderId,
            'male_caravan_id' => $bullId,
            'joined_at' => self::START,
            'sanitary_status_at_entry' => 'APT',
            'snapshot_scrotal_circumference' => 37.0,
            'service_capacity' => 'HIGH',
            'status' => 'COMPLETED',
            'retired_at' => self::WITHDRAWAL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (self::COWS as $tag => [$calvedOn, $verdict]) {
            $cowId = $this->animal($companyId, $tag, $rodeo, $this->category('VACA'), $rodeoGeneral);
            $this->calving($cowId, $calvedOn);
            $this->exposed($companyId, $orderId, $roundId, $cowId, $verdict, $userId);
        }

        foreach (self::READY as $tag => $calvedOn) {
            $cowId = $this->animal($companyId, $tag, $ready, $this->category('VACA'), $rodeoGeneral);
            $this->calving($cowId, $calvedOn);
        }

        foreach (self::HEIFERS as $tag => $verdict) {
            $heiferId = $this->animal($companyId, $tag, $rodeo, $this->category('VAQUILLONA'), null);
            $this->exposed($companyId, $orderId, $roundId, $heiferId, $verdict, $userId);
        }

        $this->command?->info('PostpartumRestTestSeeder: ' . self::ORDER_CODE . ' en "Descanso Rodeo Tacto" (' . $company->name . ').');
    }

    private function calving(int $cowId, string $calvedOn): void
    {
        CaravanGestation::create([
            'caravan_id' => $cowId,
            'start_date' => date('Y-m-d', (int) strtotime("{$calvedOn} -283 days")),
            'is_current' => false,
            'success' => true,
            'end_date' => $calvedOn,
            'notes' => 'Parto de prueba (descanso posparto).',
        ]);
    }

    /**
     * Exposed for the whole service, and scanned on the round unless still pending.
     */
    private function exposed(int $companyId, int $orderId, int $roundId, int $femaleId, string $verdict, mixed $userId): void
    {
        $rowId = (int) DB::table('service_order_females')->insertGetId([
            'company_id' => $companyId,
            'service_order_id' => $orderId,
            'female_caravan_id' => $femaleId,
            'reproductive_status' => 'UNCHECKED',
            'exposed_from' => self::START,
            'exposed_until' => self::WITHDRAWAL,
            'exit_reason' => 'BULLS_WITHDRAWN',
            'joined_after_start' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($verdict === 'UNCHECKED') {
            return;
        }

        $gestationId = null;
        if ($verdict === 'PREGNANT') {
            $gestationId = (int) CaravanGestation::create([
                'caravan_id' => $femaleId,
                'start_date' => self::SCAN_DAY,
                'is_current' => true,
                'gestation_stage' => 'head',
                'service_order_id' => $orderId,
                'notes' => 'Diagnóstico de prueba (descanso posparto).',
            ])->id;
        }

        DB::table('service_order_female_diagnoses')->insert([
            'company_id' => $companyId,
            'service_order_id' => $orderId,
            'diagnosis_round_id' => $roundId,
            'service_order_female_id' => $rowId,
            'female_caravan_id' => $femaleId,
            'verdict' => $verdict,
            'gestation_stage' => $verdict === 'PREGNANT' ? 'head' : null,
            'gestation_id' => $gestationId,
            'diagnosed_by_user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('service_order_females')->where('id', $rowId)->update([
            'reproductive_status' => $verdict,
            'diagnosed_at' => self::SCAN_DAY,
            'diagnosed_by_user_id' => $userId,
            'gestation_id' => $gestationId,
        ]);
    }

    /**
     * @param int[] $batchIds
     */
    private function reset(array $batchIds): void
    {
        $orderIds = ServiceOrder::withoutGlobalScopes()
            ->whereHas('servedBatches', fn ($served) => $served->whereIn('batch_id', $batchIds))
            ->orWhere('code', self::ORDER_CODE)
            ->pluck('id');
        $caravanIds = Caravan::withoutGlobalScopes()->where('identification', 'like', 'DESC-%')->pluck('id');

        DB::table('service_order_incidents')->whereIn('service_order_id', $orderIds)->delete();
        DB::table('service_order_female_diagnoses')->whereIn('service_order_id', $orderIds)->delete();
        DB::table('service_order_diagnosis_rounds')->whereIn('service_order_id', $orderIds)->delete();
        DB::table('service_order_females')->whereIn('service_order_id', $orderIds)->update(['gestation_id' => null]);
        CaravanGestation::whereIn('caravan_id', $caravanIds)->delete();
        DB::table('service_order_histories')->whereIn('service_order_id', $orderIds)->delete();
        DB::table('service_order_females')->whereIn('service_order_id', $orderIds)->delete();
        DB::table('service_order_males')->whereIn('service_order_id', $orderIds)->delete();
        ServiceOrder::withoutGlobalScopes()->whereIn('id', $orderIds)->delete();
        DB::table('caravan_movements')->whereIn('caravan_id', $caravanIds)->delete();
    }

    private function batch(int $companyId, string $name): Batch
    {
        return Batch::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $companyId, 'name' => $name],
            [
                'activity_id' => Activity::withoutGlobalScopes()->where('code', 'CRIA')->value('id'),
                'batch_type_id' => BatchType::withoutGlobalScopes()->where('code', 'OPERATIONAL')->value('id'),
                'is_confined' => false,
                'is_active' => true,
                'is_system' => false,
                'observaciones' => 'Escenario de prueba del descanso posparto.',
            ]
        );
    }

    private function category(string $code): ?int
    {
        $id = AnimalCategory::withoutGlobalScopes()->where('code', $code)->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function animal(int $companyId, string $tag, Batch $batch, ?int $categoryId, mixed $subcategoryId, string $sex = 'H'): int
    {
        return (int) Caravan::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $companyId, 'identification' => $tag],
            [
                'batch_id' => $batch->id,
                'sex' => $sex,
                'teeth' => $sex === 'M' ? 6 : 4,
                'category_id' => $categoryId,
                'subcategory_id' => $subcategoryId,
                'entry_weight' => $sex === 'M' ? 760 : 430,
                'entry_date' => '2025-03-01',
                'is_breeding_eligible' => true,
                'breeding_exclusion_reason' => null,
            ]
        )->id;
    }

    private function bull(int $companyId, Batch $paddock): int
    {
        $bullId = $this->animal($companyId, 'DESC-TR-01', $paddock, $this->category('TORO'), null, 'M');

        BullHealthEvaluation::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $companyId, 'caravan_id' => $bullId],
            [
                'last_evaluation_date' => '2026-07-15',
                'scrotal_circumference_cm' => 37.0,
                'body_condition_score' => 3.5,
                'libido' => 'ALTA',
                'status' => 'APT',
                'observations' => 'Escenario de prueba: toro apto para servicio.',
            ]
        );

        return $bullId;
    }

    private function order(int $companyId, mixed $userId, Batch $rodeo): int
    {
        $order = ServiceOrder::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'code' => self::ORDER_CODE,
            'status' => 'BULLS_WITHDRAWN',
            'service_type' => 'single',
            'is_controlled_service' => false,
            'target_bull_ratio' => 3.0,
            'planned_start_date' => self::START,
            'actual_start_date' => self::START,
            'planned_end_date' => self::WITHDRAWAL,
            'actual_end_date' => self::WITHDRAWAL,
            'requested_by_user_id' => $userId,
            'approved_by_user_id' => $userId,
            'approved_at' => self::START,
            'executed_at' => self::START,
            'observations' => 'Escenario de prueba del descanso posparto.',
        ]);
        ServiceOrderBatch::forOrder($order, (int) $rodeo->id);

        return (int) $order->id;
    }

    private function round(int $companyId, int $orderId): int
    {
        return (int) DB::table('service_order_diagnosis_rounds')->insertGetId([
            'company_id' => $companyId,
            'service_order_id' => $orderId,
            'round_date' => self::SCAN_DAY,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
