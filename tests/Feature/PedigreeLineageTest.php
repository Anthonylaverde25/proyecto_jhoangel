<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Concerns\ActsAsCompanyOwner;
use App\Models\Company;
use App\Models\Tenant;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\GestationLossReason;
use App\Models\CaravanLineage;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\AnimalCategory;
use App\Application\DTOs\RegisterCaravanDTO;
use App\Application\UseCases\Caravans\UpsertCaravanUseCase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PedigreeLineageTest extends TestCase
{
    use ActsAsCompanyOwner;

    private Tenant $tenant;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Manually migrate Landlord database (which is :memory: in phpunit.xml)
        Artisan::call('migrate');
        
        // 2. Create Tenant (this automatically triggers tenant database creation and runs tenant migrations)
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);
        
        // 3. Initialize Tenancy context
        tenancy()->initialize($this->tenant);

        // 4. Get the seeded company (created automatically during Tenant::create() seeding hook)
        $this->company = Company::first();
        $this->assertNotNull($this->company);

        // Mock CompanyContext to return our seeded company
        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $this->actAsOwnerOfEveryCompany();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        
        $this->tenant->delete();
        Artisan::call('migrate:rollback');

        parent::tearDown();
    }

    public function test_can_register_birth_and_create_lineage_and_close_gestation(): void
    {
        // Get an existing batch from seeder
        $batch = \App\Models\Batch::first();
        $this->assertNotNull($batch);

        // 1. Create a mother with active gestation and a father
        $upsertUseCase = $this->app->make(UpsertCaravanUseCase::class);

        // Create Father
        $fatherDto = new RegisterCaravanDTO(
            identification: 'FATHER-01',
            sex: AnimalSex::MALE,
            category: 'toro',
            teeth: 4,
            entryWeight: 450.0,
            batchId: $batch->id
        );
        $upsertUseCase($fatherDto);
        $father = Caravan::where('identification', 'FATHER-01')->first();

        // Create Mother (pregnant)
        $motherDto = new RegisterCaravanDTO(
            identification: 'MOTHER-01',
            sex: AnimalSex::FEMALE,
            category: 'vaca',
            teeth: 4,
            entryWeight: 380.0,
            isEmpty: false,
            gestationStage: 'body',
            batchId: $batch->id
        );
        $upsertUseCase($motherDto);
        $mother = Caravan::where('identification', 'MOTHER-01')->first();

        // Verify active gestation exists
        $gestation = CaravanGestation::where('caravan_id', $mother->id)->first();
        $this->assertTrue((bool)$gestation->is_current);

        // Link father as potential sire (optional observation in system)
        $gestation->sires()->attach($father->id, ['is_confirmed' => false]);

        // 2. Call bulk-birth endpoint to register birth
        $response = $this->postJson('http://test.localhost/api/caravans/bulk-birth', [
            'births' => [
                [
                    'calf_identification' => 'CALF-01',
                    'calf_sex' => 'H',
                    'calf_category' => 'ternera',
                    'calf_teeth' => 0,
                    'calf_weight' => 45.5,
                    'birth_date' => '2026-05-23',
                    'batch_id' => $batch->id,
                    'mother_id' => $mother->id,
                    'father_id' => $father->id,
                    'gestation_id' => $gestation->id
                ]
            ]
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('0.identification', 'CALF-01');

        // 3. Verify calf was created in DB
        $calf = Caravan::where('identification', 'CALF-01')->first();
        $this->assertNotNull($calf);

        // 4. Verify gestation was closed as successful
        $gestationUpdated = CaravanGestation::find($gestation->id);
        $this->assertFalse((bool)$gestationUpdated->is_current);
        $this->assertTrue((bool)$gestationUpdated->success);
        $this->assertEquals('2026-05-23', $gestationUpdated->end_date->format('Y-m-d'));

        // 5. Verify father is now confirmed sire in pivot
        $confirmedSire = $gestationUpdated->sires()->where('sire_id', $father->id)->first();
        $this->assertNotNull($confirmedSire);
        $this->assertTrue((bool)$confirmedSire->pivot->is_confirmed);

        // 6. Verify lineage was created
        $lineage = CaravanLineage::where('caravan_id', $calf->id)->first();
        $this->assertNotNull($lineage);
        $this->assertEquals($mother->id, $lineage->mother_id);
        $this->assertEquals($father->id, $lineage->father_id);
        $this->assertEquals($gestation->id, $lineage->gestation_id);
        $this->assertTrue($lineage->is_nursing);

        // 7. Verify mother is now marked as empty
        $mother->refresh();
        $this->assertTrue($mother->femaleDetail->is_empty);
    }

    public function test_can_register_gestation_loss(): void
    {
        // 1. Create Mother (pregnant)
        $upsertUseCase = $this->app->make(UpsertCaravanUseCase::class);
        $motherDto = new RegisterCaravanDTO(
            identification: 'MOTHER-02',
            sex: AnimalSex::FEMALE,
            category: 'vaca',
            teeth: 4,
            entryWeight: 380.0,
            isEmpty: false,
            gestationStage: 'body'
        );
        $upsertUseCase($motherDto);
        $mother = Caravan::where('identification', 'MOTHER-02')->first();
        $gestation = CaravanGestation::where('caravan_id', $mother->id)->first();

        // Find loss reason "ABORTION"
        $lossReason = GestationLossReason::where('code', 'ABORTION')->first();
        $this->assertNotNull($lossReason);

        // 2. Call gestation-loss endpoint
        $response = $this->postJson("http://test.localhost/api/caravans/{$mother->id}/gestation-loss", [
            'loss_reason_id' => $lossReason->id,
            'loss_notes' => 'Early spontaneous abortion.',
            'loss_date' => '2026-05-23'
        ]);

        $response->assertStatus(200);

        // 3. Verify gestation closed as failed
        $gestationUpdated = CaravanGestation::find($gestation->id);
        $this->assertFalse((bool)$gestationUpdated->is_current);
        $this->assertFalse((bool)$gestationUpdated->success);
        $this->assertEquals($lossReason->id, $gestationUpdated->loss_reason_id);
        $this->assertEquals('Early spontaneous abortion.', $gestationUpdated->loss_notes);

        // 4. Verify mother is empty
        $mother->refresh();
        $this->assertTrue($mother->femaleDetail->is_empty);
    }

    public function test_can_wean_calf(): void
    {
        $batch = \App\Models\Batch::first();
        $this->assertNotNull($batch);

        // 1. Setup mother and calf with lineage
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'MOTHER-03',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 4,
        ]);

        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-03',
            'sex' => AnimalSex::MALE,
            'teeth' => 0,
        ]);

        $lineage = CaravanLineage::create([
            'caravan_id' => $calf->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-05-01',
            'is_nursing' => true,
        ]);

        // 2. Wean it. The endpoint is gone (every weaning now has a weaning order), but this use
        // case is still the last step of every weaning, so its behaviour is checked directly.
        $movementId = $this->wean(\App\Application\DTOs\WeanCaravanDTO::fromArray([
            'caravan_id' => $calf->id,
            'target_batch_id' => $batch->id,
            'weaning_date' => '2026-05-30',
            'weaning_weight' => 180.5,
            'new_category' => 'novillito',
            'notes' => 'Weaning in test',
        ]));

        $this->assertGreaterThan(0, $movementId);

        // 3. Verify calf is weaned
        $lineage->refresh();
        $this->assertFalse($lineage->is_nursing);

        // 4. Verify batch and category changed
        $calf->refresh();
        $this->assertEquals($batch->id, $calf->batch_id);
        $novillitoCatId = \App\Models\AnimalCategory::where('code', 'NOVILLITO')->value('id');
        $this->assertEquals($novillitoCatId, $calf->category_id);

        // 5. Verify weight is recorded in caravan_weights
        $weight = \App\Models\CaravanWeight::where('caravan_id', $calf->id)->first();
        $this->assertNotNull($weight);
        $this->assertEquals(180.5, $weight->weight);
        $this->assertTrue((bool)$weight->current);

        // 6. Verify movement is recorded in caravan_movements
        $movement = \App\Models\CaravanMovement::where('caravan_id', $calf->id)->first();
        $this->assertNotNull($movement);
        $this->assertEquals('WEANING', $movement->type);
        $this->assertEquals('Weaning in test', $movement->observations);

        // 7. A second weaning of the same calf is a broken domain invariant.
        $this->expectException(\App\Core\Exceptions\DomainException::class);
        $this->wean(\App\Application\DTOs\WeanCaravanDTO::fromArray([
            'caravan_id' => $calf->id,
            'target_batch_id' => $batch->id,
            'weaning_date' => '2026-05-30',
            'weaning_weight' => 180.5,
        ]));
    }

    public function test_can_wean_several_calves_with_their_own_category(): void
    {
        $batch = \App\Models\Batch::first();
        $this->assertNotNull($batch);

        // Setup two calves with lineages
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'MOTHER-BULK',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 6,
        ]);

        $calf1 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-BULK-1',
            'sex' => AnimalSex::MALE,
            'teeth' => 0,
        ]);

        $calf2 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-BULK-2',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 0,
        ]);

        $lineage1 = CaravanLineage::create([
            'caravan_id' => $calf1->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-05-01',
            'is_nursing' => true,
        ]);

        $lineage2 = CaravanLineage::create([
            'caravan_id' => $calf2->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-05-01',
            'is_nursing' => true,
        ]);

        foreach ([
            [$calf1, 190.0, 'novillito', 'Bulk weaning calf 1'],
            [$calf2, 175.0, 'vaquillona', 'Bulk weaning calf 2'],
        ] as [$calf, $weight, $category, $notes]) {
            $this->wean(\App\Application\DTOs\WeanCaravanDTO::fromArray([
                'caravan_id' => $calf->id,
                'target_batch_id' => $batch->id,
                'weaning_date' => '2026-05-30',
                'weaning_weight' => $weight,
                'new_category' => $category,
                'notes' => $notes,
            ]));
        }

        // Verify both are weaned
        $lineage1->refresh();
        $lineage2->refresh();
        $this->assertFalse($lineage1->is_nursing);
        $this->assertFalse($lineage2->is_nursing);

        // Verify batch and category changed
        $calf1->refresh();
        $calf2->refresh();
        $this->assertEquals($batch->id, $calf1->batch_id);
        $novillitoCatId = \App\Models\AnimalCategory::where('code', 'NOVILLITO')->value('id');
        $this->assertEquals($novillitoCatId, $calf1->category_id);
        $this->assertEquals($batch->id, $calf2->batch_id);
        $vaquillonaCatId = \App\Models\AnimalCategory::where('code', 'VAQUILLONA')->value('id');
        $this->assertEquals($vaquillonaCatId, $calf2->category_id);

        // Verify weights registered
        $weight1 = \App\Models\CaravanWeight::where('caravan_id', $calf1->id)->first();
        $weight2 = \App\Models\CaravanWeight::where('caravan_id', $calf2->id)->first();
        $this->assertNotNull($weight1);
        $this->assertEquals(190.0, $weight1->weight);
        $this->assertNotNull($weight2);
        $this->assertEquals(175.0, $weight2->weight);
    }

    public function test_can_wean_into_a_new_batch_and_keep_ternero_category(): void
    {
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'MOTHER-ATOMIC',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 4,
        ]);

        $calf1 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-ATOMIC-1',
            'sex' => AnimalSex::MALE,
            'teeth' => 0,
        ]);

        $calf2 = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-ATOMIC-2',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 0,
        ]);

        CaravanLineage::create([
            'caravan_id' => $calf1->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-05-01',
            'is_nursing' => true,
        ]);

        CaravanLineage::create([
            'caravan_id' => $calf2->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-05-01',
            'is_nursing' => true,
        ]);

        // The first calf creates the batch, the second one joins it (ternero / ternera categories).
        $this->wean(\App\Application\DTOs\WeanCaravanDTO::fromArray([
            'caravan_id' => $calf1->id,
            'new_batch' => ['name' => 'Lote Destete Atomico 2026'],
            'weaning_date' => '2026-06-01',
            'weaning_weight' => 205.5,
            'new_category' => 'ternero',
            'notes' => 'Atomic wean calf 1',
        ]));

        // Verify the new batch was created in DB
        $createdBatch = \App\Models\Batch::where('name', 'Lote Destete Atomico 2026')->first();
        $this->assertNotNull($createdBatch);

        $this->wean(\App\Application\DTOs\WeanCaravanDTO::fromArray([
            'caravan_id' => $calf2->id,
            'target_batch_id' => $createdBatch->id,
            'weaning_date' => '2026-06-01',
            'weaning_weight' => 195.0,
            'new_category' => 'ternera',
            'notes' => 'Atomic wean calf 2',
        ]));

        // Verify calves were placed into the new batch
        $calf1->refresh();
        $calf2->refresh();
        $this->assertEquals($createdBatch->id, $calf1->batch_id);
        $this->assertEquals($createdBatch->id, $calf2->batch_id);

        // Verify categories were updated
        $terneroCatId = \App\Models\AnimalCategory::where('code', 'TERNERO')->value('id');
        $this->assertEquals($terneroCatId, $calf1->category_id);
        $this->assertEquals($terneroCatId, $calf2->category_id);

        // Verify both lineages marked is_nursing = false
        $this->assertFalse((bool) CaravanLineage::where('caravan_id', $calf1->id)->value('is_nursing'));
        $this->assertFalse((bool) CaravanLineage::where('caravan_id', $calf2->id)->value('is_nursing'));
    }

    public function test_can_register_birth_inheriting_sire_from_gestation(): void
    {
        $batch = \App\Models\Batch::first();
        $this->assertNotNull($batch);

        $upsertUseCase = $this->app->make(UpsertCaravanUseCase::class);

        // Create Father
        $fatherDto = new RegisterCaravanDTO(
            identification: 'FATHER-INHERIT',
            sex: AnimalSex::MALE,
            category: 'toro',
            teeth: 4,
            entryWeight: 450.0,
            batchId: $batch->id
        );
        $upsertUseCase($fatherDto);
        $father = Caravan::where('identification', 'FATHER-INHERIT')->first();

        // Create Mother (pregnant)
        $motherDto = new RegisterCaravanDTO(
            identification: 'MOTHER-INHERIT',
            sex: AnimalSex::FEMALE,
            category: 'vaca',
            teeth: 4,
            entryWeight: 380.0,
            isEmpty: false,
            gestationStage: 'body',
            batchId: $batch->id
        );
        $upsertUseCase($motherDto);
        $mother = Caravan::where('identification', 'MOTHER-INHERIT')->first();

        // Get gestation and link father as its confirmed sire (confirmed at the chute)
        $gestation = CaravanGestation::where('caravan_id', $mother->id)->first();
        $gestation->sires()->attach($father->id, ['is_confirmed' => true]);

        // Call bulk-birth without father_id in request
        $response = $this->postJson('http://test.localhost/api/caravans/bulk-birth', [
            'births' => [
                [
                    'calf_identification' => 'CALF-INHERIT',
                    'calf_sex' => 'H',
                    'calf_category' => 'ternera',
                    'calf_teeth' => 0,
                    'calf_weight' => 42.0,
                    'birth_date' => '2026-05-23',
                    'batch_id' => $batch->id,
                    'mother_id' => $mother->id,
                    'father_id' => null,
                    'gestation_id' => $gestation->id
                ]
            ]
        ]);

        $response->assertStatus(201);

        // Verify calf was created with lineage inheriting the father
        $calf = Caravan::where('identification', 'CALF-INHERIT')->first();
        $this->assertNotNull($calf);

        $lineage = CaravanLineage::where('caravan_id', $calf->id)->first();
        $this->assertNotNull($lineage);
        $this->assertEquals($father->id, $lineage->father_id);

        // Verify sire is still confirmed in the closed gestation
        $confirmedSire = $gestation->sires()->where('sire_id', $father->id)->first();
        $this->assertNotNull($confirmedSire);
        $this->assertTrue((bool)$confirmedSire->pivot->is_confirmed);
    }

    public function test_an_unconfirmed_single_candidate_is_not_inherited_at_birth(): void
    {
        $batch = \App\Models\Batch::first();
        $upsertUseCase = $this->app->make(UpsertCaravanUseCase::class);
        $upsertUseCase(new RegisterCaravanDTO(identification: 'FATHER-PENDING', sex: AnimalSex::MALE, category: 'toro', teeth: 4, entryWeight: 450.0, batchId: $batch->id));
        $upsertUseCase(new RegisterCaravanDTO(identification: 'MOTHER-PENDING', sex: AnimalSex::FEMALE, category: 'vaca', teeth: 4, entryWeight: 380.0, isEmpty: false, gestationStage: 'body', batchId: $batch->id));
        $father = Caravan::where('identification', 'FATHER-PENDING')->first();
        $mother = Caravan::where('identification', 'MOTHER-PENDING')->first();
        $gestation = CaravanGestation::where('caravan_id', $mother->id)->first();
        $gestation->sires()->attach($father->id, ['is_confirmed' => false]);

        $this->postJson('http://test.localhost/api/caravans/bulk-birth', ['births' => [[
            'calf_identification' => 'CALF-PENDING', 'calf_sex' => 'H', 'calf_category' => 'ternera', 'calf_teeth' => 0,
            'birth_date' => '2026-05-23', 'batch_id' => $batch->id, 'mother_id' => $mother->id, 'father_id' => null,
            'gestation_id' => $gestation->id,
        ]]])->assertStatus(201);

        $calf = Caravan::where('identification', 'CALF-PENDING')->first();
        $this->assertNull(CaravanLineage::where('caravan_id', $calf->id)->value('father_id'));
    }

    public function test_can_register_birth_with_null_father(): void
    {
        $batch = \App\Models\Batch::first();
        $this->assertNotNull($batch);

        $upsertUseCase = $this->app->make(UpsertCaravanUseCase::class);

        // Create Mother (pregnant) without sires
        $motherDto = new RegisterCaravanDTO(
            identification: 'MOTHER-PREGNANT-BUY',
            sex: AnimalSex::FEMALE,
            category: 'vaca',
            teeth: 4,
            entryWeight: 380.0,
            isEmpty: false,
            gestationStage: 'body',
            batchId: $batch->id
        );
        $upsertUseCase($motherDto);
        $mother = Caravan::where('identification', 'MOTHER-PREGNANT-BUY')->first();
        $gestation = CaravanGestation::where('caravan_id', $mother->id)->first();

        // Call bulk-birth without father_id in request
        $response = $this->postJson('http://test.localhost/api/caravans/bulk-birth', [
            'births' => [
                [
                    'calf_identification' => 'CALF-NULL-FATHER',
                    'calf_sex' => 'M',
                    'calf_category' => 'ternero',
                    'calf_teeth' => 0,
                    'calf_weight' => 40.0,
                    'birth_date' => '2026-05-23',
                    'batch_id' => $batch->id,
                    'mother_id' => $mother->id,
                    'father_id' => null,
                    'gestation_id' => $gestation->id
                ]
            ]
        ]);

        $response->assertStatus(201);

        $calf = Caravan::where('identification', 'CALF-NULL-FATHER')->first();
        $this->assertNotNull($calf);

        // Verify lineage was created but father is null
        $lineage = CaravanLineage::where('caravan_id', $calf->id)->first();
        $this->assertNotNull($lineage);
        $this->assertNull($lineage->father_id);
    }

    public function test_can_wean_calf_to_own_batch_resolving_company_renspa(): void
    {
        // 1. Create own batch (farm_id = null)
        $batchType = \App\Models\BatchType::where('code', 'OPERATIONAL')->first();
        $ownBatch = \App\Models\Batch::create([
            'company_id' => $this->company->id,
            'name' => 'OWN-BATCH-TEST',
            'farm_id' => null,
            'batch_type_id' => $batchType->id,
        ]);

        // 2. Setup mother and calf with lineage
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'MOTHER-OWN',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 4,
        ]);

        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-OWN',
            'sex' => AnimalSex::MALE,
            'teeth' => 0,
        ]);

        $lineage = CaravanLineage::create([
            'caravan_id' => $calf->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-05-01',
            'is_nursing' => true,
        ]);

        // 3. Wean it into the own batch
        $this->wean(\App\Application\DTOs\WeanCaravanDTO::fromArray([
            'caravan_id' => $calf->id,
            'target_batch_id' => $ownBatch->id,
            'weaning_date' => '2026-05-30',
            'weaning_weight' => 195.0,
            'new_category' => 'novillito',
            'notes' => 'Weaned to own batch',
        ]));

        // 4. Verify batch and category changed
        $calf->refresh();
        $this->assertEquals($ownBatch->id, $calf->batch_id);

        // 5. Verify movement is recorded with company's renspa
        $movement = \App\Models\CaravanMovement::where('caravan_id', $calf->id)
            ->where('type', 'WEANING')
            ->first();
        $this->assertNotNull($movement);
        $this->assertEquals($this->company->renspa, $movement->renspa);
    }

    public function test_service_order_transfer_to_own_batch_resolves_company_renspa(): void
    {
        // 1. Create own batch
        $batchType = \App\Models\BatchType::where('code', 'OPERATIONAL')->first();
        $ownBatch = \App\Models\Batch::create([
            'company_id' => $this->company->id,
            'name' => 'OWN-BATCH-SO',
            'farm_id' => null,
            'batch_type_id' => $batchType->id,
        ]);

        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-SO',
            'sex' => AnimalSex::MALE,
            'teeth' => 2,
        ]);

        // 2. Bring the bull into the serviced batch through the repository
        $repo = $this->app->make(\App\Infrastructure\Persistence\EloquentServiceOrderRepository::class);
        $repo->moveBullsToBatch([$calf->id], $ownBatch->id, $this->company->id, now()->toDateString(), 'SO-TEST-001');

        // 3. Verify movement created with company's renspa
        $movement = \App\Models\CaravanMovement::where('caravan_id', $calf->id)
            ->where('type', 'TRANSFER')
            ->first();
        $this->assertNotNull($movement);
        $this->assertEquals($this->company->renspa, $movement->renspa);
    }

    public function test_can_get_single_caravan_pedigree_and_inbreeding_breakdown(): void
    {
        // 1. Create Sire and Dam with lineage
        $sire = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'SIRE-TEST-01',
            'sex' => AnimalSex::MALE,
            'teeth' => 8,
        ]);

        $dam = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'DAM-TEST-01',
            'sex' => AnimalSex::FEMALE,
            'teeth' => 6,
        ]);

        $calf = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => 'CALF-TEST-01',
            'sex' => AnimalSex::MALE,
            'teeth' => 0,
        ]);

        CaravanLineage::create([
            'caravan_id' => $calf->id,
            'father_id' => $sire->id,
            'mother_id' => $dam->id,
            'birth_date' => '2026-06-01',
            'is_nursing' => false,
        ]);

        // 2. Call GET /caravans/{id}/pedigree
        $response = $this->getJson("http://test.localhost/api/caravans/{$calf->id}/pedigree");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'animal' => [
                'id', 'identification', 'label', 'is_tagged', 'sex', 'birth_date',
                'breed', 'category', 'subcategory', 'status', 'in_herd',
                'death_date', 'exit_date', 'exit_order_code', 'batch_id', 'batch_name', 'farm_name',
            ],
            'ancestors',
            'bloodline' => [
                'sire_status', 'sire_identification_method', 'has_cross_company_parent',
                'paternal_line', 'maternal_line', 'founders',
                'known_blood_pct', 'unknown_origin_pct', 'breed_composition',
            ],
            'inbreeding' => ['f', 'risk', 'risk_label', 'field_action', 'is_lower_bound', 'common_ancestors'],
            'completeness' => ['by_generation', 'known_by_generation', 'possible_by_generation', 'max_depth_known', 'index_5g'],
            'pending_paternity',
        ]);

        $this->assertEquals('CALF-TEST-01', $response->json('animal.identification'));
        $this->assertEquals(0.0, $response->json('inbreeding.f'));
        $this->assertEquals('NONE', $response->json('inbreeding.risk'));
        $ancestors = collect($response->json('ancestors'))->keyBy('position');
        $this->assertEquals('SIRE-TEST-01', $ancestors['S']['identification']);
        $this->assertEquals('DAM-TEST-01', $ancestors['D']['identification']);
    }

    private function wean(\App\Application\DTOs\WeanCaravanDTO $dto): int
    {
        return app(\App\Application\UseCases\Caravans\WeanCaravanUseCase::class)($dto);
    }
}
