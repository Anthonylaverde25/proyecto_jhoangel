<?php

declare(strict_types=1);

namespace Tests\Feature\Paddocks;

use App\Models\Activity;
use App\Models\AnimalCategory;
use App\Models\Batch;
use App\Models\BatchType;
use App\Models\Caravan;
use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use App\Models\Company;
use App\Models\Farm;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Models\Paddock;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActsAsCompanyOwner;
use Tests\Support\TestPartner;
use Tests\TestCase;

/**
 * A tenant with one company, signed in as its owner, plus helpers for paddocks and batches.
 */
abstract class PaddockTestCase extends TestCase
{
    use ActsAsCompanyOwner;

    protected Tenant $tenant;
    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);
        tenancy()->initialize($this->tenant);

        $this->company = Company::first();

        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $this->actAsOwnerOfEveryCompany();
        $this->withoutSeededPaddocks();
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

    protected function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, 'http://test.localhost/api' . $uri, $data, ['X-Company-ID' => (string) $this->company->id]);
    }

    /** Signs in as a member with that role in the company. */
    protected function actAs(SystemRole $role): User
    {
        $user = User::create(['name' => $role->value, 'email' => strtolower($role->value) . '-' . uniqid() . '@prueba.com', 'password' => bcrypt('secret123')]);
        DB::table('company_user')->insert([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role_id' => RoleIds::of($role),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    /** A provider's farm: a batch on it is external. */
    protected function externalFarm(): Farm
    {
        $providerId = TestPartner::create(['name' => 'Cabaña San Pedro', 'cuit' => '30-99887766-5', 'is_active' => true])->id;

        return Farm::create(['name' => 'Origen', 'renspa' => '01.002.3.00456/00', 'provider_id' => $providerId, 'is_active' => true]);
    }

    protected function paddock(string $name, string $kind = 'PASTURE', ?string $area = '100', bool $active = true): Paddock
    {
        return Paddock::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'kind' => $kind,
            'area_ha' => $area,
            'is_active' => $active,
        ]);
    }

    protected function batch(string $name, string $typeCode = 'OPERATIONAL', string $activity = 'CRIA', ?int $farmId = null): Batch
    {
        return Batch::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'farm_id' => $farmId,
            'activity_id' => Activity::where('code', $activity)->value('id'),
            'batch_type_id' => BatchType::where('code', $typeCode)->value('id'),
            'is_active' => true,
        ]);
    }

    protected function animal(string $tag, Batch $batch, string $category = 'VACA', string $sex = 'H'): Caravan
    {
        $caravan = Caravan::create([
            'company_id' => $this->company->id,
            'identification' => $tag,
            'sex' => $sex,
            'teeth' => 0,
            'batch_id' => $batch->id,
            'category_id' => AnimalCategory::where('code', $category)->value('id'),
        ]);
        // The batch head count the app keeps up to date on every movement.
        $batch->update(['caravans_count' => Caravan::where('batch_id', $batch->id)->count()]);

        return $caravan;
    }
}
