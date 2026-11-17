<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Core\Access\PermissionCatalog;
use App\Core\Enums\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * The settings module (Configuración): OWNER and ADMIN hold all of it; FOREMAN holds none of it.
 * Every write of the company configuration is guarded; reading the catalogs stays open to any
 * member because the work screens use them as selectors.
 */
class SettingsAccessTest extends VeterinaryTestCase
{
    private User $foreman;

    /** Writes of the company configuration, with the submodule that guards them. */
    private const WRITES = [
        ['PATCH', '/company/fiscal-data', 'settings.company.write'],
        ['GET', '/company/members', 'settings.users.manage'],
        ['GET', '/ai-activity', 'settings.ai_activity.view'],
        ['PUT', '/activities/config', 'settings.livestock.write'],
        ['PATCH', '/activities/1/toggle', 'settings.livestock.write'],
        ['PATCH', '/weighing-types/1/active', 'settings.livestock.write'],
        ['GET', '/warehouses/next-code', 'settings.supplies.write'],
        ['POST', '/warehouses', 'settings.supplies.write'],
        ['PATCH', '/warehouses/1', 'settings.supplies.write'],
        ['PATCH', '/warehouses/1/default', 'settings.supplies.write'],
        ['PATCH', '/warehouses/1/active', 'settings.supplies.write'],
        ['POST', '/units-of-measure', 'settings.supplies.write'],
        ['PATCH', '/units-of-measure/1', 'settings.supplies.write'],
        ['PATCH', '/units-of-measure/1/active', 'settings.supplies.write'],
        ['POST', '/item-categories', 'settings.supplies.write'],
        ['PATCH', '/item-categories/1', 'settings.supplies.write'],
        ['PATCH', '/item-categories/1/active', 'settings.supplies.write'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->foreman = User::create([
            'name' => 'Encargado',
            'email' => 'encargado-' . uniqid() . '@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->linkUserToCompany($this->foreman, (int) $this->company->id, SystemRole::FOREMAN);
    }

    public function test_the_catalog_groups_configuration_in_its_own_module(): void
    {
        $this->assertSame(
            ['settings.company', 'settings.users', 'settings.staff', 'settings.livestock', 'settings.supplies', 'settings.ai', 'settings.ai_activity'],
            DB::table('submodules')->where('code', 'like', 'settings.%')->orderBy('sort_order')->pluck('code')->all()
        );
        $this->assertFalse(DB::table('modules')->where('code', 'company')->exists());
        $this->assertFalse(DB::table('submodules')->where('code', 'herd.settings')->exists());
        $this->assertFalse(PermissionCatalog::isGrantable('settings.users.manage'));
        $this->assertTrue(PermissionCatalog::isGrantable('settings.supplies.write'));
    }

    public function test_me_gives_the_owner_all_of_settings_and_the_foreman_none(): void
    {
        $permissionsOf = fn (User $user) => collect($this->as($user, 'GET', '/me')->assertOk()->json('companies'))
            ->firstWhere('id', $this->company->id)['permissions'];

        $settings = array_values(array_filter(PermissionCatalog::codes(), fn (string $code) => str_starts_with($code, 'settings.')));

        $this->assertEqualsCanonicalizing($settings, array_values(array_intersect($permissionsOf($this->user), $settings)));
        $this->assertSame([], array_values(array_intersect($permissionsOf($this->foreman), $settings)));
    }

    public function test_the_foreman_cannot_change_the_company_configuration(): void
    {
        foreach (self::WRITES as [$method, $path, $permission]) {
            $this->as($this->foreman, $method, $path)
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN')
                ->assertJsonPath('permissions', [$permission]);
        }
    }

    public function test_the_owner_passes_the_permission_check_on_every_write(): void
    {
        foreach (self::WRITES as [$method, $path]) {
            $status = $this->as($this->user, $method, $path)->status();

            // Empty payloads and fake ids fail validation or lookup: what matters is that the
            // permission middleware let the request through.
            $this->assertNotSame(403, $status, "{$method} {$path} answered 403 to the owner");
        }
    }

    public function test_the_foreman_still_reads_the_catalogs_used_as_selectors(): void
    {
        foreach (['/activities', '/weighing-types', '/warehouses', '/units-of-measure', '/item-categories', '/breeds', '/animal-categories'] as $path) {
            $this->as($this->foreman, 'GET', $path)->assertOk();
        }
    }

    public function test_the_configuration_writes_moved_out_of_the_legacy_routes_require_a_token(): void
    {
        $headers = ['X-Company-ID' => (string) $this->company->id];

        $this->putJson($this->url('/activities/config'), [], $headers)->assertUnauthorized();
        $this->patchJson($this->url('/activities/1/toggle'), [], $headers)->assertUnauthorized();
        $this->patchJson($this->url('/weighing-types/1/active'), [], $headers)->assertUnauthorized();
    }

    public function test_a_single_grant_opens_supplies_to_the_foreman(): void
    {
        $membership = (int) DB::table('company_user')
            ->where('user_id', $this->foreman->id)
            ->where('company_id', $this->company->id)
            ->value('id');

        $this->as($this->user, 'POST', "/company/members/{$membership}/permissions", [
            'permission' => 'settings.supplies.write',
            'reason' => 'Crea el termo del campo',
        ])->assertStatus(201);

        $this->assertNotSame(403, $this->as($this->foreman, 'POST', '/warehouses')->status());
        $this->as($this->foreman, 'PUT', '/activities/config')->assertForbidden();
    }

    private function as(User $user, string $method, string $path, array $payload = []): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $payload);
    }
}
