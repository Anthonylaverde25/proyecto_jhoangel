<?php

declare(strict_types=1);

namespace Tests\Feature\Dehornings;

use App\Core\Enums\CastrationStatus;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanCastration;
use App\Models\CaravanDeath;
use App\Models\CaravanDehorning;
use App\Models\CaravanLineage;
use App\Models\Company;
use App\Models\DeathCause;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderMale;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\ActsAsCompanyOwner;
use Tests\TestCase;

class DehorningCandidatesTest extends TestCase
{
    use ActsAsCompanyOwner;

    private Tenant $tenant;
    private Company $company;
    private Batch $batch;
    private Batch $otherBatch;
    private int $terneroCatId;
    private int $novillitoCatId;
    private int $novilloCatId;
    private int $toritoCatId;
    private int $toroCatId;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);
        tenancy()->initialize($this->tenant);

        $this->company = Company::first();
        $this->assertNotNull($this->company);

        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $this->batch = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote Descorne Test', 'is_active' => true]);
        $this->otherBatch = Batch::create(['company_id' => $this->company->id, 'name' => 'Otro Lote', 'is_active' => true]);

        $categories = AnimalCategory::pluck('id', 'code');
        $this->terneroCatId = (int) $categories['TERNERO'];
        $this->novillitoCatId = (int) $categories['NOVILLITO'];
        $this->novilloCatId = (int) $categories['NOVILLO'];
        $this->toritoCatId = (int) $categories['TORITO'];
        $this->toroCatId = (int) $categories['TORO'];

        $this->actAsOwnerOfEveryCompany();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        parent::tearDown();
    }

    public function test_candidates_endpoint_includes_all_male_stages_and_batch_overview_counts_them(): void
    {
        $mother = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'CAND-MOTHER',
            'sex' => 'H',
            'category_id' => AnimalCategory::where('code', 'VACA')->value('id'),
            'teeth' => 6,
        ]);

        // 1. Eligible untagged nursing calf (castrated)
        $untagged = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => null,
            'sex' => 'M',
            'category_id' => $this->terneroCatId,
            'teeth' => 0,
        ]);
        CaravanLineage::create([
            'caravan_id' => $untagged->id,
            'mother_id' => $mother->id,
            'birth_date' => '2026-09-01',
            'is_nursing' => true,
        ]);
        CaravanCastration::create([
            'company_id' => $this->company->id,
            'caravan_id' => $untagged->id,
            'castrated_on' => '2026-10-01',
            'from_category_id' => $this->terneroCatId,
        ]);

        // 2. Eligible novillito
        Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'CAND-NOVTO-01',
            'sex' => 'M',
            'category_id' => $this->novillitoCatId,
            'teeth' => 2,
        ]);

        // 3. Eligible novillo
        Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'CAND-NOV-01',
            'sex' => 'M',
            'category_id' => $this->novilloCatId,
            'teeth' => 4,
        ]);

        // 4. Eligible torito in active service order
        $torito = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'CAND-TORITO-01',
            'sex' => 'M',
            'category_id' => $this->toritoCatId,
            'teeth' => 2,
        ]);
        $so = ServiceOrder::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'code' => 'SO-DH-CAND',
            'status' => 'APPROVED',
            'planned_start_date' => '2026-10-01',
        ]);
        \App\Models\ServiceOrderBatch::forOrder($so, (int) $so->batch_id);
        ServiceOrderMale::create([
            'company_id' => $this->company->id,
            'service_order_id' => $so->id,
            'male_caravan_id' => $torito->id,
            'status' => 'ACTIVE',
        ]);

        // 5. Eligible toro (with previously voided dehorning -> eligible again)
        $toro = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'CAND-TORO-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);
        CaravanDehorning::create([
            'company_id' => $this->company->id,
            'caravan_id' => $toro->id,
            'dehorned_on' => '2026-08-01',
            'category_id' => $this->toroCatId,
            'voided_at' => now(),
            'void_reason' => 'Error de carga',
        ]);

        // 6. Ineligible: already actively dehorned novillo
        $already = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'ALREADY-DH-01',
            'sex' => 'M',
            'category_id' => $this->novilloCatId,
            'teeth' => 4,
        ]);
        CaravanDehorning::create([
            'company_id' => $this->company->id,
            'caravan_id' => $already->id,
            'dehorned_on' => '2026-09-01',
            'category_id' => $this->novilloCatId,
        ]);

        // 7. Ineligible: dead male
        $dead = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DEAD-DH-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);
        $cause = DeathCause::firstOrCreate(['code' => 'DH_CAUSE'], ['name' => 'Accidente', 'is_active' => true]);
        CaravanDeath::create([
            'company_id' => $this->company->id,
            'caravan_id' => $dead->id,
            'death_date' => '2026-10-01',
            'death_cause_id' => $cause->id,
            'from_batch_id' => $this->batch->id,
            'death_batch_id' => $this->otherBatch->id,
        ]);

        // 8. Ineligible: male in another batch
        Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->otherBatch->id,
            'identification' => 'OTHER-BATCH-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);

        $response = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/batches/{$this->batch->id}/dehorning-candidates");

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertCount(5, $data);

        $byId = collect($data)->keyBy('id');
        $this->assertSame('Cría sin caravana', $byId[$untagged->id]['caravan_number']);
        $this->assertNull($byId[$untagged->id]['visual_tag']);
        $this->assertTrue($byId[$untagged->id]['is_nursing']);
        $this->assertSame(CastrationStatus::CASTRATED->value, $byId[$untagged->id]['castration_status']);
        $this->assertTrue($byId[$untagged->id]['preselected']);

        $tags = array_column($data, 'caravan_number');
        $this->assertContains('CAND-NOVTO-01', $tags);
        $this->assertContains('CAND-NOV-01', $tags);
        $this->assertContains('CAND-TORITO-01', $tags);
        $this->assertContains('CAND-TORO-01', $tags);
        $this->assertNotContains('ALREADY-DH-01', $tags);
        $this->assertNotContains('DEAD-DH-01', $tags);
        $this->assertNotContains('OTHER-BATCH-01', $tags);

        // Overview count matches
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/batches/{$this->batch->id}/overview")
            ->assertOk()
            ->assertJsonPath('dehorning_candidate_count', 5);
    }
}
