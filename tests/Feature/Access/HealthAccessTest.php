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
 * The health module (Sanidad): OWNER and ADMIN hold all of it; FOREMAN holds none of it. The
 * bulls' health verdict stays readable by any member, because choosing a bull for service hides
 * the unfit ones with it.
 */
class HealthAccessTest extends VeterinaryTestCase
{
    private User $foreman;

    /** Every guarded health route, with the permission that opens it. */
    private const GUARDED = [
        ['POST', '/veterinarians', 'health.veterinarians.write'],
        ['PATCH', '/veterinarians/1', 'health.veterinarians.write'],
        ['POST', '/veterinarians/1/invite', 'health.veterinarians.write'],
        ['GET', '/veterinarian-assignments', 'health.veterinarians.view'],
        ['POST', '/veterinarian-assignments', 'health.veterinarians.write'],
        ['DELETE', '/veterinarian-assignments/1', 'health.veterinarians.write'],
        ['GET', '/diagnostic-protocols', 'health.protocols.view'],
        ['GET', '/diagnostic-protocols/shipped-without-report', 'health.protocols.view'],
        ['GET', '/diagnostic-protocols/1', 'health.protocols.view'],
        ['POST', '/diagnostic-protocols', 'health.protocols.write'],
        ['POST', '/diagnostic-protocols/1/void', 'health.protocols.void'],
        ['GET', '/veterinary-portal-directory', 'health.portal.view'],
        ['GET', '/veterinary-portal-tokens', 'health.portal.view'],
        ['POST', '/veterinary-portal-tokens', 'health.portal.write'],
        ['POST', '/veterinary-portal-tokens/1/reissue', 'health.portal.write'],
        ['DELETE', '/veterinary-portal-tokens/1', 'health.portal.write'],
        ['POST', '/pre-service/bull-evaluations', 'health.evaluations.write'],
        ['POST', '/pre-service/evaluation-sheets', 'health.evaluations.write'],
        ['POST', '/pre-service/lab-results', 'health.evaluations.write'],
        ['POST', '/caravans/1/diagnoses', 'health.evaluations.write'],
        ['PATCH', '/diagnoses/1/resolve', 'health.evaluations.write'],
        ['GET', '/pre-service/bulls/1/clinical-history', 'health.evaluations.view'],
        ['POST', '/work-templates/tor-01/process', 'health.evaluations.write'],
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

    public function test_the_catalog_has_the_health_module_and_only_owner_and_admin_hold_it(): void
    {
        $this->assertSame(
            ['health.evaluations', 'health.protocols', 'health.veterinarians', 'health.portal'],
            DB::table('submodules')->where('code', 'like', 'health.%')->orderBy('sort_order')->pluck('code')->all()
        );

        $health = array_values(array_filter(PermissionCatalog::codes(), fn (string $code) => str_starts_with($code, 'health.')));
        $grantsOf = fn (string $role) => DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('roles.code', $role)
            ->where('permissions.code', 'like', 'health.%')
            ->pluck('permissions.code')
            ->all();

        $this->assertEqualsCanonicalizing($health, $grantsOf('OWNER'));
        $this->assertEqualsCanonicalizing($health, $grantsOf('ADMIN'));
        $this->assertSame([], $grantsOf('FOREMAN'));
        $this->assertSame([], $grantsOf('VETERINARIAN'));
    }

    public function test_the_foreman_is_kept_out_of_health(): void
    {
        foreach (self::GUARDED as [$method, $path, $permission]) {
            $this->as($this->foreman, $method, $path)
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN')
                ->assertJsonPath('permissions', [$permission]);
        }
    }

    public function test_the_veterinarians_list_opens_with_any_health_permission_that_needs_it(): void
    {
        $this->as($this->foreman, 'GET', '/veterinarians')
            ->assertForbidden()
            ->assertJsonPath('permissions', ['health.veterinarians.view', 'health.evaluations.write', 'health.protocols.write']);
    }

    public function test_the_owner_passes_the_permission_check_on_every_health_route(): void
    {
        foreach (self::GUARDED as [$method, $path]) {
            // Empty payloads and fake ids fail validation or lookup: what matters is that the
            // permission middleware let the request through.
            $this->assertNotSame(403, $this->as($this->user, $method, $path)->status(), "{$method} {$path} answered 403 to the owner");
        }
    }

    public function test_the_foreman_still_reads_the_bulls_health_to_choose_them_for_service(): void
    {
        $this->as($this->foreman, 'GET', '/pre-service/bulls')->assertOk();
        $this->as($this->foreman, 'GET', '/pathogens')->assertOk();
    }

    private function as(User $user, string $method, string $path, array $payload = []): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $payload);
    }
}
