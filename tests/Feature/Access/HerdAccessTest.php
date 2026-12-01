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
 * Hacienda (herd.*): FOREMAN views and operates every submodule but never voids; OWNER and ADMIN
 * hold all of it. Lists and lookups of caravans and batches stay open to any member, because
 * orders, sales, service and the assistant pick from them.
 */
class HerdAccessTest extends VeterinaryTestCase
{
    private User $foreman;
    private User $outsider;

    /** Guarded herd routes, with the permission that opens them. */
    private const GUARDED = [
        ['GET', '/caravans/1', 'herd.animals.view'],
        ['GET', '/caravans/1/datasheet', 'herd.animals.view'],
        ['POST', '/caravans/replacement-release/preview', 'herd.animals.view'],
        ['GET', '/caravans/movements', 'herd.animals.view'],
        ['GET', '/caravans/1/movements', 'herd.animals.view'],
        ['GET', '/caravans/1/pedigree', 'herd.animals.view'],
        ['GET', '/caravans/1/descendants', 'herd.animals.view'],
        ['GET', '/genetics/kinship', 'herd.animals.view'],
        ['GET', '/genetics/inbreeding', 'herd.animals.view'],
        ['GET', '/genetics/mating-simulation', 'herd.animals.view'],
        ['GET', '/caravans/1/category-changes', 'herd.animals.view'],
        ['GET', '/replacement/heifers', 'herd.animals.view'],
        ['POST', '/caravans', 'herd.animals.write'],
        ['POST', '/caravans/bulk', 'herd.animals.write'],
        ['POST', '/caravans/import', 'herd.animals.write'],
        ['POST', '/caravans/register-new', 'herd.animals.write'],
        ['POST', '/caravans/tag', 'herd.animals.write'],
        ['POST', '/caravans/deaths', 'herd.animals.write'],
        ['POST', '/caravans/castrations', 'herd.animals.write'],
        ['POST', '/caravans/dehornings', 'herd.animals.write'],
        ['GET', '/batches/1/dehorning-candidates', 'herd.animals.view'],
        ['POST', '/caravans/bulk-breeding-eligibility', 'herd.animals.write'],
        ['POST', '/caravans/category-changes', 'herd.animals.write'],
        ['POST', '/work-templates/ing-01/process', 'herd.animals.write'],
        ['POST', '/caravans/castrations/1/void', 'herd.animals.void'],
        ['POST', '/caravans/dehornings/1/void', 'herd.animals.void'],
        ['GET', '/batches/reserve', 'herd.batches.write'],
        ['POST', '/batches', 'herd.batches.write'],
        ['GET', '/batches/1', 'herd.batches.view'],
        ['GET', '/batches/1/overview', 'herd.batches.view'],
        ['GET', '/batches/1/weights', 'herd.batches.view'],
        ['POST', '/batches/assign-to-own', 'herd.batches.write'],
        ['PATCH', '/batches/1/activity', 'herd.batches.write'],
        ['PATCH', '/batches/1/management', 'herd.batches.write'],
        ['GET', '/caravans/1/weights', 'herd.weighings.view'],
        ['GET', '/batches/1/weighing-orders', 'herd.weighings.view'],
        ['POST', '/caravans/1/weights', 'herd.weighings.write'],
        ['POST', '/caravans/bulk-weights', 'herd.weighings.write'],
        ['POST', '/weighing-orders/register-batch', 'herd.weighings.write'],
        ['POST', '/caravans/bulk-transfer', 'herd.transfers.write'],
        ['GET', '/activities/movements', 'herd.transfers.view'],
        ['POST', '/transfer-orders', 'herd.transfers.write'],
        ['POST', '/transfer-orders/1/cancel', 'herd.transfers.write'],
        ['POST', '/transfer-orders/1/execute', 'herd.orders.execute'],
    ];

    /** Only voiding is out of the foreman's reach (an issued transfer order: see the test below). */
    private const FOREMAN_DENIED = [
        ['POST', '/caravans/castrations/1/void', 'herd.animals.void'],
        ['POST', '/caravans/dehornings/1/void', 'herd.animals.void'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->foreman = $this->member('encargado', SystemRole::FOREMAN);
        // A member without any herd permission (the veterinarian role holds none).
        $this->outsider = $this->member('veterinario', SystemRole::VETERINARIAN);
    }

    public function test_the_foreman_holds_every_herd_permission_but_voiding(): void
    {
        $herd = array_values(array_filter(PermissionCatalog::codes(), fn (string $code) => str_starts_with($code, 'herd.')));
        $foreman = DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('roles.code', 'FOREMAN')
            ->where('permissions.code', 'like', 'herd.%')
            ->pluck('permissions.code')
            ->all();

        $this->assertEqualsCanonicalizing(
            array_values(array_filter($herd, fn (string $code) => !str_ends_with($code, '.void'))),
            $foreman
        );
        $this->assertNotContains('herd.weighings.void', PermissionCatalog::codes());
    }

    public function test_a_member_without_herd_permissions_is_kept_out_of_every_guarded_route(): void
    {
        foreach (self::GUARDED as [$method, $path, $permission]) {
            $response = $this->as($this->outsider, $method, $path)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->assertContains($permission, $response->json('permissions'), "{$method} {$path}");
        }
    }

    public function test_the_foreman_passes_every_guarded_route_but_voiding(): void
    {
        $denied = array_map(fn (array $route) => "{$route[0]} {$route[1]}", self::FOREMAN_DENIED);

        foreach (self::GUARDED as [$method, $path]) {
            $status = $this->as($this->foreman, $method, $path)->status();

            if (in_array("{$method} {$path}", $denied, true)) {
                $this->assertSame(403, $status, "{$method} {$path} should be denied to the foreman");
            } else {
                // Empty payloads and fake ids fail validation or lookup: what matters is that the
                // permission middleware let the request through.
                $this->assertNotSame(403, $status, "{$method} {$path} answered 403 to the foreman");
            }
        }
    }

    public function test_the_owner_passes_every_guarded_route(): void
    {
        foreach (self::GUARDED as [$method, $path]) {
            $this->assertNotSame(403, $this->as($this->user, $method, $path)->status(), "{$method} {$path} answered 403 to the owner");
        }
    }

    public function test_lists_and_lookups_stay_open_to_any_member(): void
    {
        foreach ([['GET', '/caravans'], ['GET', '/caravans/summary'], ['GET', '/batches'], ['GET', '/weighing-types'], ['GET', '/death-causes']] as [$method, $path]) {
            $this->as($this->outsider, $method, $path)->assertOk();
        }

        $this->assertNotSame(403, $this->as($this->outsider, 'POST', '/caravans/lookup', ['tags' => []])->status());
    }

    private function member(string $prefix, SystemRole $role): User
    {
        $user = User::create([
            'name' => ucfirst($prefix) . ' de prueba',
            'email' => $prefix . '-' . uniqid() . '@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->linkUserToCompany($user, (int) $this->company->id, $role);

        return $user;
    }

    private function as(User $user, string $method, string $path, array $payload = []): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $payload);
    }
}
