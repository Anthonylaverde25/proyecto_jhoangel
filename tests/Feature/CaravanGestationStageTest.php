<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Concerns\ActsAsCompanyOwner;
use App\Models\Company;
use App\Models\Tenant;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\GestationStage;
use App\Application\DTOs\RegisterCaravanDTO;
use App\Application\UseCases\Caravans\UpsertCaravanUseCase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CaravanGestationStageTest extends TestCase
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

        // 4. Create Company for tests
        $this->company = Company::create([
            'name' => 'Test Ranch',
            'renspa' => '123456789012',
            'location' => 'Test Location',
            'is_active' => true,
        ]);
        
        // Mock CompanyContext to return our test company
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
        
        // Deleting the tenant triggers database deletion hook
        $this->tenant->delete();
        
        // Reset migrations/tables in central db
        Artisan::call('migrate:rollback');

        parent::tearDown();
    }

    public function test_migration_added_gestation_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('caravan_gestations', 'gestation_stage'));
        $this->assertTrue(Schema::hasColumn('caravan_gestations', 'gestation_months'));
    }

    public function test_can_upsert_pregnant_caravan_with_gestation_stage(): void
    {
        $useCase = $this->app->make(UpsertCaravanUseCase::class);

        $dto = new RegisterCaravanDTO(
            identification: 'CARAVAN-PREG-1',
            sex: AnimalSex::FEMALE,
            category: 'vaquillona',
            teeth: 2,
            entryWeight: 350.0,
            isEmpty: false, // preñada
            gestationStage: 'body'
        );

        $result = $useCase($dto);
        $this->assertEquals('created', $result->action);

        // Verify the Caravan was created
        $caravan = Caravan::where('identification', 'CARAVAN-PREG-1')->first();
        $this->assertNotNull($caravan);

        // The declared stage is kept; months were not declared, so none are invented.
        $gestation = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertNotNull($gestation);
        $this->assertEquals(GestationStage::BODY, $gestation->gestation_stage);
        $this->assertNull($gestation->gestation_months);
        $this->assertTrue($gestation->is_current);
    }

    public function test_pregnant_caravan_without_stage_nor_months_is_accepted(): void
    {
        // Many producers only declare "pregnant": stage and months stay empty, never defaulted.
        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'CARAVAN-PREG-ONLY',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => false,
        ]);

        $response->assertStatus(201);

        $caravan = Caravan::where('identification', 'CARAVAN-PREG-ONLY')->first();
        $gestation = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertNotNull($gestation);
        $this->assertNull($gestation->gestation_stage);
        $this->assertNull($gestation->gestation_months);
        $this->assertTrue((bool) $gestation->is_current);
    }

    public function test_api_validation_accepts_valid_gestation_stage(): void
    {
        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'CARAVAN-OK-1',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => false,
            'gestation_stage' => 'tail',
        ]);

        $response->assertStatus(201);
        
        $caravan = Caravan::where('identification', 'CARAVAN-OK-1')->first();
        $this->assertNotNull($caravan);

        $gestation = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertNotNull($gestation);
        $this->assertEquals(GestationStage::TAIL, $gestation->gestation_stage);
        $this->assertNull($gestation->gestation_months);
    }

    public function test_api_validation_rejects_invalid_gestation_stage(): void
    {
        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'CARAVAN-ERR-2',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => false,
            'gestation_stage' => 'invalid_stage',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['gestation_stage']);
    }

    public function test_api_validation_does_not_require_gestation_stage_when_empty(): void
    {
        // When is_empty = true (vacia), gestation_stage is not required and no gestation is created
        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'CARAVAN-EMPTY-1',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => true,
        ]);

        $response->assertStatus(201);
        
        $caravan = Caravan::where('identification', 'CARAVAN-EMPTY-1')->first();
        $this->assertNotNull($caravan);

        $gestationCount = CaravanGestation::where('caravan_id', $caravan->id)->count();
        $this->assertEquals(0, $gestationCount);
    }

    public function test_can_upsert_pregnant_caravan_with_gestation_months_only(): void
    {
        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'CARAVAN-MONTHS-1',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => false,
            'gestation_months' => 1.5,
        ]);

        $response->assertStatus(201);

        $caravan = Caravan::where('identification', 'CARAVAN-MONTHS-1')->first();
        $this->assertNotNull($caravan);

        $gestation = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertNotNull($gestation);
        $this->assertEquals(GestationStage::BODY, $gestation->gestation_stage);
        $this->assertEquals(1.5, $gestation->gestation_months);
    }

    public function test_can_upsert_pregnant_caravan_with_gestation_stage_only_without_inventing_months(): void
    {
        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'CARAVAN-STAGE-1',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => false,
            'gestation_stage' => 'tail',
        ]);

        $response->assertStatus(201);

        $caravan = Caravan::where('identification', 'CARAVAN-STAGE-1')->first();
        $this->assertNotNull($caravan);

        $gestation = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertNotNull($gestation);
        $this->assertEquals(GestationStage::TAIL, $gestation->gestation_stage);
        $this->assertNull($gestation->gestation_months);
    }

    public function test_a_load_saying_empty_never_ends_a_current_pregnancy(): void
    {
        // 1. Create a pregnant caravan via API
        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'MOTHER-1',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => false,
            'gestation_stage' => 'body',
        ]);
        $response->assertStatus(201);

        $caravan = Caravan::where('identification', 'MOTHER-1')->first();
        $this->assertNotNull($caravan);
        $gestation = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertTrue((bool)$gestation->is_current);
        $this->assertNull($gestation->success);

        // 2. Update the same caravan to empty (is_empty = true)
        $responseUpdate = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'MOTHER-1',
            'sex' => 'H',
            'category' => 'vaquillona',
            'teeth' => 2,
            'is_empty' => true,
        ]);
        $responseUpdate->assertStatus(200);

        // 3. The load never ends the pregnancy: the operator is told instead
        $gestationKept = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertTrue((bool)$gestationKept->is_current);
        $this->assertNull($gestationKept->success);
        $this->assertNull($gestationKept->end_date);
        $this->assertStringContainsString('MOTHER-1 sigue preñada', implode(' ', $responseUpdate->json('warnings')));
        $this->assertFalse((bool) $caravan->fresh()->femaleDetail->is_empty);
    }

    public function test_bulk_entry_saying_empty_never_ends_a_current_pregnancy(): void
    {
        $this->withoutMiddleware();
        $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'MOTHER-2',
            'sex' => 'H',
            'category' => 'vaca',
            'teeth' => 4,
            'is_empty' => false,
            'gestation_stage' => 'body',
        ])->assertStatus(201);
        $caravan = Caravan::where('identification', 'MOTHER-2')->first();

        $response = $this->postJson('http://test.localhost/api/caravans/bulk', [
            'caravans' => [
                ['identification' => 'MOTHER-2', 'sex' => 'H', 'category' => 'vaca', 'teeth' => 6, 'is_empty' => true],
            ],
        ]);

        $response->assertStatus(201);
        $this->assertStringContainsString('MOTHER-2 sigue preñada', implode(' ', $response->json('warnings')));
        $this->assertTrue((bool) CaravanGestation::where('caravan_id', $caravan->id)->first()->is_current);
        $this->assertSame(6, (int) $caravan->fresh()->teeth);
    }

    public function test_a_load_saying_empty_says_nothing_when_she_is_not_pregnant(): void
    {
        $this->withoutMiddleware();
        $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'EMPTY-1',
            'sex' => 'H',
            'category' => 'vaca',
            'teeth' => 4,
            'is_empty' => true,
        ])->assertStatus(201);

        $response = $this->postJson('http://test.localhost/api/caravans', [
            'identification' => 'EMPTY-1',
            'sex' => 'H',
            'category' => 'vaca',
            'teeth' => 4,
            'is_empty' => true,
        ]);

        $response->assertStatus(200);
        $this->assertSame([], $response->json('warnings'));
    }

    public function test_can_import_caravans_with_gestations_and_service_order(): void
    {
        // 1. Create a provider, farm and a batch (safely using firstOrCreate)
        $provider = \Tests\Support\TestPartner::firstOrCreate(
            ['cuit' => '30123456781'],
            ['name' => 'Test Provider', 'is_active' => true]
        );

        $farm = \App\Models\Farm::firstOrCreate(
            ['renspa' => '12.345.6.78910/11'],
            [
                'name' => 'Test Farm',
                'provider_id' => $provider->id,
                'is_active' => true,
            ]
        );

        $batch = \App\Models\Batch::firstOrCreate(
            ['company_id' => $this->company->id, 'name' => 'Lote 5'],
            [
                'farm_id' => $farm->id,
                'is_active' => true,
            ]
        );

        // 2. Create a service order associated with the batch
        $so = \App\Models\ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $batch->id,
            'code' => 'SO-TEST-123',
            'status' => 'APPROVED',
            'service_type' => 'IATF',
            'planned_start_date' => date('Y-m-d'),
        ]);
        \App\Models\ServiceOrderBatch::forOrder($so, (int) $so->batch_id);

        // 3. Perform import of a pregnant cow
        $response = $this->postJson('http://test.localhost/api/caravans/import', [
            'work_type' => 'update',
            'service_order_id' => $so->id,
            'rows' => [
                [
                    'identification' => 'IMP-COW-1',
                    'category' => 'vaca',
                    'sex' => 'H',
                    'teeth' => '4',
                    'diagnostico' => 'Preñada',
                    'estadioestimado' => 'cuerpo',
                ]
            ]
        ]);

        $response->assertStatus(201);

        $caravan = Caravan::where('identification', 'IMP-COW-1')->first();
        $this->assertNotNull($caravan);

        $gestation = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertNotNull($gestation);
        $this->assertEquals(GestationStage::BODY, $gestation->gestation_stage);
        $this->assertNull($gestation->gestation_months);
        $this->assertEquals($so->id, $gestation->service_order_id);
        $this->assertTrue((bool)$gestation->is_current);

        // 3. An imported "empty" never ends the pregnancy
        $responseEmpty = $this->postJson('http://test.localhost/api/caravans/import', [
            'work_type' => 'update',
            'rows' => [
                [
                    'identification' => 'IMP-COW-1',
                    'category' => 'vaca',
                    'sex' => 'H',
                    'teeth' => '4',
                    'diagnostico' => 'Vacía',
                ]
            ]
        ]);

        $responseEmpty->assertStatus(201);

        $gestationKept = CaravanGestation::where('caravan_id', $caravan->id)->first();
        $this->assertTrue((bool)$gestationKept->is_current);
        $this->assertNull($gestationKept->success);
        $warning = $responseEmpty->json('data.warnings.0');
        $this->assertSame(1, $warning['row']);
        $this->assertStringContainsString('IMP-COW-1 sigue preñada (orden', $warning['reason']);

        // 4. Nor is she set apart with the empty ones
        $empties = \App\Models\Batch::create(['company_id' => $this->company->id, 'name' => 'Vacias Test', 'is_active' => true]);
        $batchBefore = $caravan->fresh()->batch_id;
        $this->postJson('http://test.localhost/api/caravans/import', [
            'work_type' => 'update',
            'empty_destination_batch_id' => $empties->id,
            'rows' => [
                ['identification' => 'IMP-COW-1', 'category' => 'vaca', 'sex' => 'H', 'teeth' => '4', 'diagnostico' => 'Vacía'],
            ],
        ])->assertStatus(201);
        $this->assertSame($batchBefore, $caravan->fresh()->batch_id);
        $this->assertTrue((bool) CaravanGestation::where('caravan_id', $caravan->id)->first()->is_current);
    }
}
