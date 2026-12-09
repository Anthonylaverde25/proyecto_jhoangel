<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Tenant;
use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\ServiceOrder;
use App\Models\Batch;
use App\Models\Farm;
use Tests\Support\TestPartner;
use App\Models\User;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\GestationStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ImportOCRGestationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Company $company;
    private User $user;
    private ServiceOrder $serviceOrder;
    private Caravan $femaleCaravan;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Manually migrate Landlord database
        Artisan::call('migrate');

        // 2. Create Tenant
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);

        // 3. Initialize Tenancy
        tenancy()->initialize($this->tenant);

        // 4. Create Company
        $this->company = Company::create([
            'name' => 'Test ranch for Gestation OCR',
            'renspa' => '999999999999',
            'location' => 'Patagonia',
            'is_active' => true,
        ]);

        // Mock CompanyContext
        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        // 5. Create User
        $this->user = User::create([
            'name'     => 'Operator',
            'email'    => 'operator@ranch.com',
            'password' => bcrypt('password'),
        ]);

        // CompanyContextMiddleware ahora exige pertenencia real a la compañía del header
        // X-Company-ID, así que el fixture debe declarar el vínculo en `company_user`.
        \Illuminate\Support\Facades\DB::table('company_user')->insert([
            'company_id' => $this->company->id,
            'user_id'    => $this->user->id,
            'role_id'    => \App\Infrastructure\Access\RoleIds::of(\App\Core\Enums\SystemRole::OWNER),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 6. Create Provider, Farm, Batch, Service Order
        $provider = TestPartner::firstOrCreate(
            ['cuit' => '30987654321'],
            ['name' => 'Gestation Provider', 'is_active' => true]
        );
        // Inside this test's company: a farm of another company cannot hold this company's batch.
        $farm = Farm::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('renspa', '01.02.0.00001/01')
            ->first();
        if (!$farm) {
            $farm = Farm::create([
                'company_id' => $this->company->id,
                'renspa' => '01.02.0.00001/01',
                'name' => 'Section A',
                'provider_id' => $provider->id,
                'is_active' => true
            ]);
        }

        $batch = Batch::firstOrCreate(
            ['company_id' => $this->company->id, 'name' => 'Lote Recría - 3'],
            ['farm_id' => $farm->id, 'is_active' => true]
        );

        $this->serviceOrder = ServiceOrder::create([
            'company_id'         => $this->company->id,
            'batch_id'           => $batch->id,
            'code'               => 'SO-20260605-092008-5727',
            'status'             => 'APPROVED',
            'service_type'       => 'IATF',
            'planned_start_date' => date('Y-m-d'),
        ]);
        \App\Models\ServiceOrderBatch::forOrder($this->serviceOrder, (int) $this->serviceOrder->batch_id);

        // 7. Create female caravan
        $this->femaleCaravan = Caravan::create([
            'company_id'     => $this->company->id,
            'identification' => 'CAR-6-3-466',
            'sex'            => AnimalSex::FEMALE,
            'category'       => 'vaca',
            'teeth'          => 4,
            'is_empty'       => true,
        ]);

        // Associate female with the service order by adding it to service_order_females or similar if needed
        // Let's check how females are linked to service orders in ServiceOrderTest or by db schema.
        DB::table('service_order_females')->insert([
            'company_id'        => $this->company->id,
            'service_order_id'  => $this->serviceOrder->id,
            'female_caravan_id' => $this->femaleCaravan->id,
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);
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

    public function test_can_import_gestation_ocr_pregnant_diagnosis_successfully(): void
    {
        $response = $this->actingAs($this->user)
            ->withHeaders(['X-Company-Id' => (string) $this->company->id])
            ->postJson('http://test.localhost/api/caravans/import-gestation-ocr', [
                'service_order_id' => $this->serviceOrder->id,
                'diagnosis_date'   => '2026-06-05',
                'rows'             => [
                    [
                        'identification'  => 'CAR-6-3-466',
                        'diagnostico'     => 'PREGNANT',
                        'gestation_stage' => 'cuerpo',
                    ]
                ]
            ]);

        $response->assertStatus(201);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('data.processed', 1);
        $response->assertJsonCount(0, 'data.errors');

        // Check database
        $this->femaleCaravan->refresh();
        $this->femaleCaravan->load('femaleDetail');
        $this->assertNotNull($this->femaleCaravan->femaleDetail);
        $this->assertFalse($this->femaleCaravan->femaleDetail->is_empty); // Pregnant now

        $gestation = CaravanGestation::where('caravan_id', $this->femaleCaravan->id)->first();
        $this->assertNotNull($gestation);
        $this->assertEquals(GestationStage::BODY, $gestation->gestation_stage);
        $this->assertEquals($this->serviceOrder->id, $gestation->service_order_id);
        $this->assertTrue((bool)$gestation->is_current);
    }

    public function test_validation_requires_service_order_id(): void
    {
        $response = $this->actingAs($this->user)
            ->withHeaders(['X-Company-Id' => (string) $this->company->id])
            ->postJson('http://test.localhost/api/caravans/import-gestation-ocr', [
                'diagnosis_date'   => '2026-06-05',
                'rows'             => [
                    [
                        'identification'  => 'CAR-6-3-466',
                        'diagnostico'     => 'PREGNANT',
                        'gestation_stage' => 'cuerpo',
                    ]
                ]
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['service_order_id']);
    }

    public function test_can_import_gestation_ocr_empty_diagnosis_with_batch_relocation(): void
    {
        // 1. Create target batch for empty cows
        $emptyCowsBatch = Batch::create([
            'company_id' => $this->company->id,
            'name' => 'Lote Vacías Destino',
            'is_active' => true,
        ]);

        // 2. Set the caravan's initial batch to the service order's batch
        $this->femaleCaravan->update([
            'batch_id' => $this->serviceOrder->batch_id,
            'is_empty' => false,
        ]);

        $response = $this->actingAs($this->user)
            ->withHeaders(['X-Company-Id' => (string) $this->company->id])
            ->postJson('http://test.localhost/api/caravans/import-gestation-ocr', [
                'service_order_id'    => $this->serviceOrder->id,
                'diagnosis_date'      => '2026-06-05',
                'empty_cows_batch_id' => $emptyCowsBatch->id,
                'rows'                => [
                    [
                        'identification'  => 'CAR-6-3-466',
                        'diagnostico'     => 'EMPTY',
                        'gestation_stage' => null,
                    ]
                ]
            ]);

        $response->assertStatus(201);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('data.processed', 1);

        // 3. Verify caravan is marked empty and moved to the destination batch
        $this->femaleCaravan->refresh();
        $this->femaleCaravan->load('femaleDetail');
        $this->assertNotNull($this->femaleCaravan->femaleDetail);
        $this->assertTrue($this->femaleCaravan->femaleDetail->is_empty);
        $this->assertEquals($emptyCowsBatch->id, $this->femaleCaravan->batch_id);

        // 4. Verify no gestation record was created
        $this->assertEquals(0, CaravanGestation::where('caravan_id', $this->femaleCaravan->id)->count());
    }
}
