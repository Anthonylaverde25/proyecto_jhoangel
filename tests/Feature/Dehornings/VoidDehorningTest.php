<?php

declare(strict_types=1);

namespace Tests\Feature\Dehornings;

use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\DehorningMethod;
use App\Core\Enums\DehorningStatus;
use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanDehorning;
use App\Models\Company;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsCompanyOwner;
use Tests\TestCase;

class VoidDehorningTest extends TestCase
{
    use ActsAsCompanyOwner;

    private Tenant $tenant;
    private Company $company;
    private Batch $batch;
    private int $terneroCatId;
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

        $this->batch = Batch::create(['company_id' => $this->company->id, 'name' => 'Lote Descorne Void', 'is_active' => true]);

        $categories = AnimalCategory::pluck('id', 'code');
        $this->terneroCatId = (int) $categories['TERNERO'];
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

    public function test_void_dehorning_succeeds_even_after_subsequent_category_change_and_allows_redehorning(): void
    {
        $animal = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-VOID-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);

        // Dehorned when it was TERNERO, later promoted to TORITO and TORO
        $dehorning = CaravanDehorning::create([
            'company_id' => $this->company->id,
            'caravan_id' => $animal->id,
            'dehorned_on' => '2026-03-10',
            'method' => DehorningMethod::HOT_IRON->value,
            'category_id' => $this->terneroCatId,
        ]);

        CaravanCategoryChange::create([
            'company_id' => $this->company->id,
            'caravan_id' => $animal->id,
            'from_category_id' => $this->terneroCatId,
            'to_category_id' => $this->toroCatId,
            'cause' => CategoryChangeCause::MANAGEMENT_DECISION->value,
            'occurred_on' => '2026-09-01',
        ]);

        $response = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("http://test.localhost/api/caravans/dehornings/{$dehorning->id}/void", [
                'reason' => 'Cargada por error en caravana equivocada',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('id', $dehorning->id)
            ->assertJsonPath('category_code', 'TERNERO')
            ->assertJsonPath('void_reason', 'Cargada por error en caravana equivocada');

        $dehorning->refresh();
        $this->assertNotNull($dehorning->voided_at);

        // Animal keeps TORO category and no new category change event is written
        $animal->refresh();
        $this->assertSame($this->toroCatId, (int) $animal->category_id);
        $this->assertSame(1, CaravanCategoryChange::where('caravan_id', $animal->id)->count());

        // CaravanResource reflects NOT_RECORDED
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/caravans/{$animal->id}")
            ->assertOk()
            ->assertJsonPath('data.dehorning_status', DehorningStatus::NOT_RECORDED->value)
            ->assertJsonPath('data.dehorning', null);

        // Can dehorn again now that active dehorning is voided
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('http://test.localhost/api/caravans/dehornings', [
                'dehorned_on' => '2026-10-30',
                'method' => DehorningMethod::TIPPING->value,
                'items' => [
                    ['caravan_id' => $animal->id],
                ],
            ])
            ->assertStatus(201);
    }

    public function test_refuses_voiding_nonexistent_or_already_voided_dehorning(): void
    {
        $animal = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-VOID-02',
            'sex' => 'M',
            'category_id' => $this->toritoCatId,
            'teeth' => 2,
        ]);

        $dehorning = CaravanDehorning::create([
            'company_id' => $this->company->id,
            'caravan_id' => $animal->id,
            'dehorned_on' => '2026-09-10',
            'category_id' => $this->toritoCatId,
            'voided_at' => now(),
        ]);

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("http://test.localhost/api/caravans/dehornings/{$dehorning->id}/void", [
                'reason' => 'Segundo intento',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'El descorne no existe o ya fue anulado.');
    }

    public function test_foreman_can_list_and_register_dehorning_but_only_owner_can_void(): void
    {
        $bull = Caravan::create([
            'company_id' => $this->company->id,
            'batch_id' => $this->batch->id,
            'identification' => 'DH-PERM-01',
            'sex' => 'M',
            'category_id' => $this->toroCatId,
            'teeth' => 6,
        ]);

        $foreman = User::create([
            'name' => 'Encargado Prueba',
            'email' => 'foreman-dh-' . uniqid() . '@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        DB::table('company_user')->insert([
            'company_id' => $this->company->id,
            'user_id' => $foreman->id,
            'role_id' => RoleIds::of(SystemRole::FOREMAN),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($foreman, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("http://test.localhost/api/batches/{$this->batch->id}/dehorning-candidates")
            ->assertOk();

        $storeResponse = $this->actingAs($foreman, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('http://test.localhost/api/caravans/dehornings', [
                'dehorned_on' => '2026-10-30',
                'method' => DehorningMethod::TIPPING->value,
                'items' => [
                    ['caravan_id' => $bull->id],
                ],
            ])
            ->assertStatus(201);

        $dehorningId = (int) $storeResponse->json('0.id');

        // FOREMAN cannot void (herd.animals.void)
        $this->actingAs($foreman, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("http://test.localhost/api/caravans/dehornings/{$dehorningId}/void", [
                'reason' => 'Intento encargado',
            ])
            ->assertForbidden();

        // OWNER can void
        $this->actingAs($this->companyOwner, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("http://test.localhost/api/caravans/dehornings/{$dehorningId}/void", [
                'reason' => 'Anulado por dueño',
            ])
            ->assertOk();
    }
}
