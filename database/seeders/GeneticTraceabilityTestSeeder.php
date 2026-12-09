<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\DTOs\Semen\SemenReceiptDTO;
use App\Application\UseCases\Semen\RegisterSemenReceiptUseCase;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\PartnerRole;
use App\Core\Enums\ServiceMethod;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\FieldValidationException;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Services\BatchWeightService;
use App\Core\ValueObjects\TerminalBatchTypes;
use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Breed;
use App\Models\Caravan;
use App\Models\CaravanDeath;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\Company;
use App\Models\DeathCause;
use App\Models\ExitOrder;
use App\Models\ExitOrderAnimal;
use App\Models\SemenSire;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderBatch;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use Database\Seeders\Concerns\SeedsPartners;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Integral test scenario for genetic traceability, pedigree trees (0-3 generations),
 * Artificial Insemination (external semen & own-bull SG1), mixed AI + repaso pending paternity,
 * untagged calf handling, vital statuses (DEAD / EXITED / IN_HERD), and all 7 InbreedingRisk tiers.
 *
 * Idempotent: safe to re-run without duplicating animals, sires, gestations, or orders.
 *
 *     php artisan tenants:seed --class=GeneticTraceabilityTestSeeder
 */
class GeneticTraceabilityTestSeeder extends Seeder
{
    use SeedsPartners;

    public const BATCH_NAME = 'Lote Testing Trazabilidad Genética';

    private const BUYER_CUIT = '30718000991';
    private const EXIT_ORDER_CODE = 'EG-GEN-TEST-0001';

    private const ORDER_NATURAL_CODE = 'SRV-GEN-NAT-01';
    private const ORDER_AI_CODE = 'SRV-GEN-IA-01';
    private const ORDER_MIXED_CODE = 'SRV-GEN-IA-REP-01';

    private int $companyId;

    /** @var array<string, int> */
    private array $breeds = [];

    /** @var array<string, int> */
    private array $categories = [];

    public function run(): void
    {
        $company = Company::query()->orderBy('id')->first();
        if ($company === null) {
            $this->command?->warn('GeneticTraceabilityTestSeeder: no hay compañía cargada. Se omite.');

            return;
        }

        $this->companyId = (int) $company->id;
        app(ICompanyContext::class)->setCompanyId($this->companyId);

        $criaId = Activity::withoutGlobalScopes()->where('code', 'CRIA')->value('id');
        $operationalTypeId = BatchType::withoutGlobalScopes()->where('code', 'OPERATIONAL')->value('id');
        if ($criaId === null || $operationalTypeId === null) {
            $this->command?->warn('GeneticTraceabilityTestSeeder: faltan catálogos base (Activity CRIA / BatchType OPERATIONAL). Se omite.');

            return;
        }

        $this->loadCatalogMaps();

        $mainBatch = $this->findOrCreateBatch(self::BATCH_NAME, (int) $criaId, (int) $operationalTypeId);
        $deathBatch = $this->terminalBatch('Muertos (Trazabilidad Genética)', TerminalBatchTypes::DEATH);
        $exitBatch = $this->terminalBatch('Egresos (Trazabilidad Genética)', TerminalBatchTypes::EXIT);

        // ─── Historical closed service orders (never block new live orders on mainBatch) ───
        $naturalOrder = $this->closedOrder(self::ORDER_NATURAL_CODE, (int) $mainBatch->id, ServiceMethod::NATURAL, '2018-11-01', '2025-12-31');
        $aiOrder = $this->closedOrder(self::ORDER_AI_CODE, (int) $mainBatch->id, ServiceMethod::AI, '2020-11-01', '2025-12-31');
        $mixedOrder = $this->closedOrder(self::ORDER_MIXED_CODE, (int) $mainBatch->id, ServiceMethod::AI, '2025-11-25', '2026-01-30');

        // ─── Generation 0: Founders (G1 = 0 -> UNKNOWN) ─────────────────────────────────────
        $t0Patriarca = $this->caravan('GEN-T0-PATRIARCA', (int) $deathBatch->id, AnimalSex::MALE->value, 'TORO', 'Angus', '2017-08-01', 780);
        $t0Externo = $this->caravan('GEN-T0-EXTERNO', (int) $mainBatch->id, AnimalSex::MALE->value, 'TORO', 'Hereford', '2017-08-15', 740);
        $v0Matriarca = $this->caravan('GEN-V0-MATRIARCA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Angus', '2017-08-01', 510);
        $v0AbuelaVendida = $this->caravan('GEN-V0-ABUELA-VENDIDA', (int) $exitBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Hereford', '2017-08-10', 495);
        $v0Nueva = $this->caravan('GEN-V0-NUEVA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Brangus', '2017-09-01', 490);
        $v0ReceptoraIa = $this->caravan('GEN-V0-RECEPTORA-IA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Braford', '2017-09-10', 485);

        $this->ensureDeathRecord($t0Patriarca, (int) $mainBatch->id, (int) $deathBatch->id, '2024-06-15');
        $this->ensureExitRecord($v0AbuelaVendida, (int) $mainBatch->id, (int) $criaId, '2024-11-20');

        // ─── External Semen Sires (AI) ─────────────────────────────────────────────────────
        $donJacintoIa = $this->semenSire('Don Jacinto IA', 'HBA-GEN-9001', 'Angus', 'Cabaña La Genética (IA)', null);
        $pampaRealIa = $this->semenSire('Pampa Real IA', 'HBA-GEN-9002', 'Hereford', 'Centro Genético Sur', null);

        // ─── Generation 1 (Parents known, F = 0.0% NONE) ───────────────────────────────────
        $t1Propio = $this->caravan('GEN-T1-PROPIO', (int) $mainBatch->id, AnimalSex::MALE->value, 'TORO', 'Angus', '2019-08-10', 690);
        $this->linkLineage($t1Propio, $t0Patriarca->id, null, $v0Matriarca->id, '2019-08-10', false, (int) $naturalOrder->id);

        // Own-bull SemenSire linked to GEN-T1-PROPIO (rule SG1).
        $ownBullSemen = $this->semenSire('Semen Toro Propio GEN-T1-PROPIO', 'PROP-GEN-01', 'Angus', 'Extracción Propia', (int) $t1Propio->id);
        $this->seedOwnBullStrawStockIfCryoTankExists($ownBullSemen->id);

        $v1Hermana = $this->caravan('GEN-V1-HERMANA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Angus', '2020-08-18', 470);
        $this->linkLineage($v1Hermana, $t0Patriarca->id, null, $v0Matriarca->id, '2020-08-18', false, (int) $naturalOrder->id);

        $v1Media = $this->caravan('GEN-V1-MEDIA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Cruza', '2020-09-05', 460);
        $this->linkLineage($v1Media, $t0Patriarca->id, null, $v0AbuelaVendida->id, '2020-09-05', false, (int) $naturalOrder->id);

        $t1Exogamo = $this->caravan('GEN-T1-EXOGAMO', (int) $mainBatch->id, AnimalSex::MALE->value, 'TORO', 'Hereford', '2019-09-12', 660);
        $this->linkLineage($t1Exogamo, $t0Externo->id, null, $v0Nueva->id, '2019-09-12', false, (int) $naturalOrder->id);

        $v1Exogama = $this->caravan('GEN-V1-EXOGAMA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Hereford', '2020-09-12', 455);
        $this->linkLineage($v1Exogama, $t0Externo->id, null, $v0Nueva->id, '2020-09-12', false, (int) $naturalOrder->id);

        $t1IaHijo = $this->caravan('GEN-T1-IA-HIJO', (int) $mainBatch->id, AnimalSex::MALE->value, 'TORO', 'Angus', '2021-08-25', 640);
        $this->linkLineage($t1IaHijo, null, $donJacintoIa->id, $v0Matriarca->id, '2021-08-25', false, (int) $aiOrder->id);

        $v1IaHija = $this->caravan('GEN-V1-IA-HIJA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Braford', '2021-09-02', 450);
        $this->linkLineage($v1IaHija, null, $donJacintoIa->id, $v0ReceptoraIa->id, '2021-09-02', false, (int) $aiOrder->id);

        // ─── Generation 2 (2 generations of ancestry + edge cases) ─────────────────────────
        // Outcrossed females (used as dams for G3): 4 distinct grandparents -> 0.0% NONE
        $v2Exogamia = $this->caravan('GEN-V2-EXOGAMIA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Cruza', '2022-08-14', 440);
        $this->linkLineage($v2Exogamia, $t1Propio->id, null, $v1Exogama->id, '2022-08-14', false, (int) $naturalOrder->id);

        $v2Exogamia2 = $this->caravan('GEN-V2-EXOGAMIA-2', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VACA', 'Cruza', '2023-09-05', 420);
        $this->linkLineage($v2Exogamia2, $t1Propio->id, null, $v1Exogama->id, '2023-09-05', false, (int) $naturalOrder->id);

        // Father (DEAD) x Daughter -> F = 25.0% CRITICAL
        $v2PadreHijaCritica = $this->caravan('GEN-V2-PADRE-HIJA-CRITICA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VAQUILLONA', 'Angus', '2022-08-22', 395);
        $this->linkLineage($v2PadreHijaCritica, $t0Patriarca->id, null, $v1Hermana->id, '2022-08-22', false, (int) $naturalOrder->id);

        // Full siblings -> F = 25.0% CRITICAL (PATRIARCA 12.5% + MATRIARCA 12.5%)
        $v2HermanosCritica = $this->caravan('GEN-V2-HERMANOS-CRITICA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VAQUILLONA', 'Angus', '2024-08-20', 360);
        $this->linkLineage($v2HermanosCritica, $t1Propio->id, null, $v1Hermana->id, '2024-08-20', false, (int) $naturalOrder->id);

        // Half-siblings via natural sire (PATRIARCA) -> F = 12.5% HIGH
        $t2MediosAlta = $this->caravan('GEN-T2-MEDIOS-ALTA', (int) $mainBatch->id, AnimalSex::MALE->value, 'TORITO', 'Angus', '2022-09-01', 420);
        $this->linkLineage($t2MediosAlta, $t1Propio->id, null, $v1Media->id, '2022-09-01', false, (int) $naturalOrder->id);

        // Cousins sire & half-cousin sire conceived by external AI (Pampa Real IA) -> 0.0% NONE
        $t2Primo = $this->caravan('GEN-T2-PRIMO', (int) $mainBatch->id, AnimalSex::MALE->value, 'TORITO', 'Angus', '2023-08-28', 390);
        $this->linkLineage($t2Primo, null, $pampaRealIa->id, $v1Hermana->id, '2023-08-28', false, (int) $aiOrder->id);

        $t2MedioPrimo = $this->caravan('GEN-T2-MEDIO-PRIMO', (int) $mainBatch->id, AnimalSex::MALE->value, 'TORITO', 'Hereford', '2023-09-04', 385);
        $this->linkLineage($t2MedioPrimo, null, $pampaRealIa->id, $v1Media->id, '2023-09-04', false, (int) $aiOrder->id);

        // Own-bull semen AI (SG1): stored as semen_sire_id pointing to ownBullSemen (caravan_id = GEN-T1-PROPIO) -> 12.5% HIGH
        $v2IaToroPropio = $this->caravan('GEN-V2-IA-TORO-PROPIO', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VAQUILLONA', 'Angus', '2024-09-25', 345);
        $this->linkLineage($v2IaToroPropio, null, $ownBullSemen->id, $v1Media->id, '2024-09-25', false, (int) $aiOrder->id);

        // Half-siblings via external AI sire (Don Jacinto IA) -> 12.5% HIGH with SEMEN_SIRE common ancestor
        $v2IaSemenAlta = $this->caravan('GEN-V2-IA-SEMEN-ALTA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VAQUILLONA', 'Cruza', '2024-09-18', 340);
        $this->linkLineage($v2IaSemenAlta, $t1IaHijo->id, null, $v1IaHija->id, '2024-09-18', false, (int) $naturalOrder->id);

        // Open outcrossed AI heifer -> 0.0% NONE
        $v2IaAbierta = $this->caravan('GEN-V2-IA-ABIERTA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VAQUILLONA', 'Hereford', '2024-10-02', 330);
        $this->linkLineage($v2IaAbierta, null, $pampaRealIa->id, $v1Exogama->id, '2024-10-02', false, (int) $aiOrder->id);

        // Mother only (no father, no pending gestation candidates) -> UNKNOWN (known_blood_pct = 50%)
        $v2SoloMadre = $this->caravan('GEN-V2-SOLO-MADRE', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'VAQUILLONA', 'Angus', '2025-10-08', 265);
        $this->linkLineage($v2SoloMadre, null, null, $v1Exogama->id, '2025-10-08', false, null);

        // Untagged nursing calf ("Cría de GEN-V1-MEDIA ♀") -> is_tagged = false, 12.5% HIGH
        $untaggedCalf = $this->untaggedNursingCalf((int) $mainBatch->id, $v1Media->id, '2026-09-18');
        $this->linkLineage($untaggedCalf, $t1Propio->id, null, $v1Media->id, '2026-09-18', true, (int) $naturalOrder->id);

        // ─── Generation 3 (3 complete generations) ─────────────────────────────────────────
        // First cousins (mixed AI + natural) -> 6.25% MODERATE (PATRIARCA 3.125% + MATRIARCA 3.125%)
        $c3PrimosModerada = $this->caravan('GEN-C3-PRIMOS-MODERADA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'TERNERO', 'Angus', '2025-08-20', 210);
        $this->linkLineage($c3PrimosModerada, $t2Primo->id, null, $v2Exogamia->id, '2025-08-20', false, (int) $naturalOrder->id);

        // Half-cousins -> 3.125% VERY_LOW (single common great-grandfather PATRIARCA 3.125%)
        $c3MuyBaja = $this->caravan('GEN-C3-MUY-BAJA', (int) $mainBatch->id, AnimalSex::MALE->value, 'TERNERO', 'Cruza', '2025-08-28', 215);
        $this->linkLineage($c3MuyBaja, $t2MedioPrimo->id, null, $v2Exogamia2->id, '2025-08-28', false, (int) $naturalOrder->id);

        // Accumulated inbreeding across 3 generations (already-inbred dam 25% x uncle/half-brother T1-PROPIO) -> 37.5% CRITICAL
        $c3Acumulada = $this->caravan('GEN-C3-ACUMULADA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'TERNERO', 'Angus', '2026-08-25', 85);
        $this->linkLineage($c3Acumulada, $t1Propio->id, null, $v2HermanosCritica->id, '2026-08-25', true, (int) $naturalOrder->id);

        // 3-generation outcross via external AI -> 0.0% NONE (depth = 3)
        $c3IaExogamia = $this->caravan('GEN-C3-IA-EXOGAMIA', (int) $mainBatch->id, AnimalSex::FEMALE->value, 'TERNERO', 'Angus', '2026-09-02', 82);
        $this->linkLineage($c3IaExogamia, null, $donJacintoIa->id, $v2Exogamia2->id, '2026-09-02', true, (int) $aiOrder->id);

        // Mixed AI + repaso pending paternity -> PENDING_PATERNITY, range [6.25%, 25.0%] + UNKNOWN candidate (Pampa Real IA)
        $c3PendienteRep = $this->caravan('GEN-C3-PENDIENTE-REP', (int) $mainBatch->id, AnimalSex::MALE->value, 'TERNERO', 'Angus', '2026-09-10', 78);
        $this->linkPendingMixedPaternity(
            calf: $c3PendienteRep,
            mother: $v2Exogamia,
            mixedOrder: $mixedOrder,
            birthDate: '2026-09-10',
            externalSemenSireId: $pampaRealIa->id,
            caravanCandidateIds: [$t1IaHijo->id, $t1Propio->id],
        );

        // Seeders run without model events: recompute batch headcount and average/total weight.
        app(BatchWeightService::class)->recalculateBatchWeight((int) $mainBatch->id, BatchWeightCause::MOVEMENT_IN);
    }

    private function loadCatalogMaps(): void
    {
        $this->breeds = Breed::query()->pluck('id', 'name')->map(fn ($id): int => (int) $id)->all();
        $this->categories = DB::table('animal_categories')->pluck('id', 'code')->map(fn ($id): int => (int) $id)->all();
    }

    private function findOrCreateBatch(string $name, int $activityId, int $batchTypeId): Batch
    {
        return Batch::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->companyId, 'name' => $name],
            [
                'activity_id' => $activityId,
                'batch_type_id' => $batchTypeId,
                'is_confined' => false,
                'is_active' => true,
                'is_system' => false,
                'observaciones' => 'Escenario integral de prueba para trazabilidad genética, genealogía, IA y consanguinidad (G1-G3).',
            ]
        );
    }

    private function terminalBatch(string $name, string $batchTypeCode): Batch
    {
        $typeId = (int) BatchType::withoutGlobalScopes()->where('code', $batchTypeCode)->value('id');
        $existing = Batch::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('batch_type_id', $typeId)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return Batch::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'name' => $name,
            'batch_type_id' => $typeId,
            'is_active' => false,
            'is_system' => true,
        ]);
    }

    private function caravan(
        string $identification,
        int $batchId,
        string $sex,
        string $categoryCode,
        string $breedName,
        string $entryDate,
        float $entryWeight,
    ): Caravan {
        $existing = Caravan::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('identification', $identification)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $categoryId = $this->categories[$categoryCode] ?? reset($this->categories) ?: null;
        $breedId = $this->breeds[$breedName] ?? reset($this->breeds) ?: null;

        return Caravan::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'batch_id' => $batchId,
            'identification' => $identification,
            'tagged_at' => $entryDate,
            'sex' => $sex,
            'category_id' => $categoryId,
            'breed_id' => $breedId,
            'teeth' => $sex === AnimalSex::MALE->value && $categoryCode === 'TORO' ? 6 : ($categoryCode === 'TERNERO' ? 0 : 4),
            'entry_weight' => $entryWeight,
            'entry_date' => $entryDate,
            'is_breeding_eligible' => true,
            'breeding_exclusion_reason' => null,
        ]);
    }

    private function untaggedNursingCalf(int $batchId, int $motherId, string $birthDate): Caravan
    {
        $existingId = DB::table('caravan_lineage as l')
            ->join('caravans as c', 'c.id', '=', 'l.caravan_id')
            ->where('c.company_id', $this->companyId)
            ->whereNull('c.identification')
            ->where('l.mother_id', $motherId)
            ->where('l.birth_date', $birthDate)
            ->value('c.id');

        if ($existingId !== null) {
            return Caravan::withoutGlobalScopes()->findOrFail((int) $existingId);
        }

        return Caravan::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'batch_id' => $batchId,
            'identification' => null,
            'sex' => AnimalSex::FEMALE->value,
            'category_id' => $this->categories['TERNERO'] ?? null,
            'breed_id' => $this->breeds['Angus'] ?? null,
            'teeth' => 0,
            'entry_weight' => 42,
            'entry_date' => $birthDate,
            'is_breeding_eligible' => false,
        ]);
    }

    private function semenSire(string $name, string $registryCode, string $breedName, string $studName, ?int $caravanId): SemenSire
    {
        if ($caravanId !== null) {
            $existingOwn = SemenSire::withoutGlobalScopes()
                ->where('company_id', $this->companyId)
                ->where('caravan_id', $caravanId)
                ->first();
            if ($existingOwn !== null) {
                return $existingOwn;
            }
        }

        $existing = SemenSire::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('registry_code', $registryCode)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        return SemenSire::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'name' => $name,
            'registry_code' => $registryCode,
            'breed_id' => $this->breeds[$breedName] ?? null,
            'stud_name' => $studName,
            'caravan_id' => $caravanId,
            'is_active' => true,
        ]);
    }

    private function closedOrder(string $code, int $batchId, ServiceMethod $method, string $startDate, string $endDate): ServiceOrder
    {
        $order = ServiceOrder::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->companyId, 'code' => $code],
            [
                'batch_id' => $batchId,
                'status' => ServiceOrderStatus::SUCCESS->value,
                'kind' => 'REGISTERED',
                'service_type' => $method === ServiceMethod::AI ? 'CONCEPCION' : 'ESTACIONADO',
                'service_method' => $method->value,
                'planned_start_date' => $startDate,
                'planned_end_date' => $endDate,
                'actual_start_date' => $startDate,
                'actual_end_date' => $endDate,
                'executed_at' => $endDate . ' 12:00:00',
                'observations' => 'Orden histórica cerrada para escenario de trazabilidad genética.',
            ]
        );
        if ($order->wasRecentlyCreated) {
            ServiceOrderBatch::forOrder($order, $batchId);
        }

        return $order;
    }

    private function linkLineage(
        Caravan $calf,
        ?int $fatherId,
        ?int $semenSireId,
        int $motherId,
        string $birthDate,
        bool $isNursing,
        ?int $serviceOrderId,
    ): void {
        $gestationId = null;

        if ($serviceOrderId !== null && ($fatherId !== null || $semenSireId !== null)) {
            $conceptionStart = date('Y-m-d', strtotime("{$birthDate} -283 days"));
            $gestation = CaravanGestation::query()->firstOrCreate(
                ['caravan_id' => $motherId, 'start_date' => $conceptionStart],
                [
                    'estimated_due_date' => $birthDate,
                    'is_current' => false,
                    'success' => true,
                    'end_date' => $birthDate,
                    'service_order_id' => $serviceOrderId,
                ]
            );
            $gestationId = (int) $gestation->id;

            $pivotExists = DB::table('gestation_sires')
                ->where('gestation_id', $gestationId)
                ->when($fatherId !== null, fn ($q) => $q->where('sire_id', $fatherId))
                ->when($semenSireId !== null, fn ($q) => $q->where('semen_sire_id', $semenSireId))
                ->exists();

            if (!$pivotExists) {
                DB::table('gestation_sires')->insert([
                    'gestation_id' => $gestationId,
                    'sire_id' => $fatherId,
                    'semen_sire_id' => $semenSireId,
                    'is_confirmed' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        CaravanLineage::query()->updateOrCreate(
            ['caravan_id' => $calf->id],
            [
                'mother_id' => $motherId,
                'father_id' => $fatherId,
                'semen_sire_id' => $semenSireId,
                'gestation_id' => $gestationId,
                'birth_date' => $birthDate,
                'is_nursing' => $isNursing,
                'sire_identification_method' => ($fatherId !== null || $semenSireId !== null) ? 'operational' : null,
            ]
        );
    }

    /** @param list<int> $caravanCandidateIds */
    private function linkPendingMixedPaternity(
        Caravan $calf,
        Caravan $mother,
        ServiceOrder $mixedOrder,
        string $birthDate,
        int $externalSemenSireId,
        array $caravanCandidateIds,
    ): void {
        $conceptionStart = date('Y-m-d', strtotime("{$birthDate} -283 days"));
        $gestation = CaravanGestation::query()->firstOrCreate(
            ['caravan_id' => $mother->id, 'start_date' => $conceptionStart],
            [
                'estimated_due_date' => $birthDate,
                'is_current' => false,
                'success' => true,
                'end_date' => $birthDate,
                'service_order_id' => $mixedOrder->id,
            ]
        );

        $semenPivotExists = DB::table('gestation_sires')
            ->where('gestation_id', $gestation->id)
            ->where('semen_sire_id', $externalSemenSireId)
            ->exists();
        if (!$semenPivotExists) {
            DB::table('gestation_sires')->insert([
                'gestation_id' => $gestation->id,
                'sire_id' => null,
                'semen_sire_id' => $externalSemenSireId,
                'is_confirmed' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($caravanCandidateIds as $bullId) {
            $exists = DB::table('gestation_sires')
                ->where('gestation_id', $gestation->id)
                ->where('sire_id', $bullId)
                ->exists();
            if (!$exists) {
                DB::table('gestation_sires')->insert([
                    'gestation_id' => $gestation->id,
                    'sire_id' => $bullId,
                    'semen_sire_id' => null,
                    'is_confirmed' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Record service_order_males stays so PaternityCandidates marks date compatibility clearly.
            $maleStayExists = DB::table('service_order_males')
                ->where('service_order_id', $mixedOrder->id)
                ->where('male_caravan_id', $bullId)
                ->exists();
            if (!$maleStayExists) {
                DB::table('service_order_males')->insert([
                    'company_id' => $this->companyId,
                    'service_order_id' => $mixedOrder->id,
                    'male_caravan_id' => $bullId,
                    'status' => 'COMPLETED',
                    'joined_at' => '2025-11-28',
                    'retired_at' => '2026-01-30',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        CaravanLineage::query()->updateOrCreate(
            ['caravan_id' => $calf->id],
            [
                'mother_id' => $mother->id,
                'father_id' => null,
                'semen_sire_id' => null,
                'gestation_id' => $gestation->id,
                'birth_date' => $birthDate,
                'is_nursing' => true,
                'sire_identification_method' => null,
            ]
        );
    }

    private function ensureDeathRecord(Caravan $caravan, int $fromBatchId, int $deathBatchId, string $deathDate): void
    {
        if (CaravanDeath::withoutGlobalScopes()->where('caravan_id', $caravan->id)->exists()) {
            return;
        }

        $cause = DeathCause::query()->orderBy('id')->first()
            ?? DeathCause::query()->create(['code' => 'NATURAL_DEATH', 'name' => 'Muerte natural']);

        CaravanDeath::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'caravan_id' => $caravan->id,
            'death_date' => $deathDate,
            'death_cause_id' => $cause->id,
            'from_batch_id' => $fromBatchId,
            'death_batch_id' => $deathBatchId,
            'observations' => 'Patriarca fundador fallecido en el escenario de trazabilidad genética.',
        ]);
    }

    private function ensureExitRecord(Caravan $caravan, int $fromBatchId, int $activityId, string $exitDate): void
    {
        $alreadyExited = ExitOrderAnimal::withoutGlobalScopes()
            ->where('caravan_id', $caravan->id)
            ->where('status', 'EXITED')
            ->exists();
        if ($alreadyExited) {
            return;
        }

        $buyer = $this->seedPartner(
            $this->companyId,
            self::BUYER_CUIT,
            ['name' => 'Cabaña Compradora Genética (Prueba)', 'location' => 'Tandil'],
            [PartnerRole::CUSTOMER_LIVESTOCK]
        );

        $order = ExitOrder::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->companyId, 'code' => self::EXIT_ORDER_CODE],
            [
                'kind' => 'REGISTERED',
                'reason' => 'SALE',
                'status' => 'EXECUTED',
                'buyer_partner_id' => $buyer->id,
                'exit_date' => $exitDate,
                'planned_head_count' => 1,
                'first_executed_at' => $exitDate . ' 10:00:00',
                'closed_at' => $exitDate . ' 10:00:00',
                'observations' => 'Venta histórica de abuela fundadora para trazabilidad genética.',
            ]
        );

        ExitOrderAnimal::withoutGlobalScopes()->firstOrCreate(
            ['exit_order_id' => $order->id, 'caravan_id' => $caravan->id],
            [
                'company_id' => $this->companyId,
                'status' => 'EXITED',
                'from_batch_id' => $fromBatchId,
                'activity_id' => $activityId,
                'category_id' => $this->categories['VACA'] ?? null,
                'weight_kg' => 495,
                'exited_at' => $exitDate . ' 10:00:00',
            ]
        );
    }

    /** If the cryo tank TER-01 exists, also stock straws of the own bull SG1 so UI AI flows can select it. */
    private function seedOwnBullStrawStockIfCryoTankExists(int $ownSemenSireId): void
    {
        $tankId = Warehouse::withoutGlobalScopes()->where('company_id', $this->companyId)->where('code', 'TER-01')->value('id');
        $hasStrawUom = UnitOfMeasure::withoutGlobalScopes()->where('company_id', $this->companyId)->where('code', 'STRAW')->exists();
        if ($tankId === null || !$hasStrawUom) {
            return;
        }

        try {
            app(RegisterSemenReceiptUseCase::class)(SemenReceiptDTO::fromArray([
                'occurred_at' => '2026-10-20',
                'warehouse_id' => (int) $tankId,
                'provider_id' => null,
                'idempotency_key' => 'seed-gen-own-bull-01',
                'lines' => [[
                    'semen_sire_id' => $ownSemenSireId,
                    'semen_type' => 'CONVENTIONAL',
                    'lot_code' => 'GEN-OWN-01',
                    'quantity' => '12',
                    'unit_cost' => '0',
                ]],
            ]), $this->companyId);
        } catch (FieldValidationException) {
            // Safe ignore if idempotency key or tank already operated.
        }
    }
}
