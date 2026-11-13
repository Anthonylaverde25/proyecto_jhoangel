<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use Tests\Concerns\ActsAsCompanyOwner;
use Tests\TestCase;

/**
 * The routes not yet split by module (routes/api/legacy.php) answer only with a session, like
 * every other company-scoped route.
 */
class ExampleTest extends TestCase
{
    use ActsAsCompanyOwner;

    public function test_legacy_routes_require_a_session(): void
    {
        \Illuminate\Support\Facades\Artisan::call('migrate');
        $tenant = Tenant::create(['id' => 'test-example-' . uniqid()]);
        $tenant->domains()->create(['domain' => 'test.localhost']);
        tenancy()->initialize($tenant);

        foreach (['/batches', '/caravans', '/providers', '/breeds', '/work-templates'] as $path) {
            $this->getJson("http://test.localhost/api{$path}")->assertUnauthorized();
        }

        $this->actAsOwnerOfEveryCompany();
        $this->getJson('http://test.localhost/api/batches')->assertOk();

        tenancy()->end();
        $tenant->delete();
    }
}
