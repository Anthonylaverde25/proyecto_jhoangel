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
 * Reproducción (breeding.*): FOREMAN views and operates service, tacto, calving and weaning but
 * never voids; OWNER and ADMIN hold all of it. Where every bull is and which are busy stay open.
 */
class BreedingAccessTest extends VeterinaryTestCase
{
    private User $foreman;
    private User $outsider;

    /** Guarded breeding routes, with one of the permissions that open them. */
    private const GUARDED = [
        ['GET', '/service-orders', 'breeding.services.view'],
        ['GET', '/service-orders/1', 'breeding.services.view'],
        ['GET', '/service-orders/pending-tacto-females', 'breeding.services.view'],
        ['GET', '/batches/1/service-orders', 'breeding.services.view'],
        ['GET', '/service-orders/1/bull-history', 'breeding.services.view'],
        ['GET', '/inseminations', 'breeding.services.view'],
        ['POST', '/service-orders/issue', 'breeding.services.write'],
        ['POST', '/service-orders/register', 'breeding.services.write'],
        ['POST', '/service-orders/1/replace-bull', 'breeding.services.write'],
        ['POST', '/service-orders/1/close-service', 'breeding.services.write'],
        ['PATCH', '/service-orders/1/status', 'breeding.services.write'],
        ['POST', '/service-orders/1/inseminations', 'breeding.services.write'],
        ['POST', '/batches/1/start-service', 'breeding.services.write'],
        ['POST', '/work-templates/lser-01/process', 'breeding.services.write'],
        ['POST', '/service-orders/1/inseminations/1/void', 'breeding.services.void'],
        ['POST', '/service-orders/1/void', 'breeding.services.void'],
        ['GET', '/service-orders/1/diagnosis', 'breeding.diagnosis.view'],
        ['GET', '/service-orders/1/closing-preview', 'breeding.diagnosis.view'],
        ['POST', '/service-orders/1/close-diagnosis', 'breeding.diagnosis.write'],
        ['POST', '/service-orders/1/ai-diagnoses', 'breeding.diagnosis.write'],
        ['POST', '/caravans/bulk-gestation-diagnosis', 'breeding.diagnosis.write'],
        ['POST', '/caravans/1/abortion', 'breeding.diagnosis.write'],
        ['POST', '/caravans/import-gestation-ocr', 'breeding.diagnosis.write'],
        ['GET', '/birth-orders', 'breeding.births.view'],
        ['GET', '/caravans/births-history', 'breeding.births.view'],
        ['GET', '/paternity/pending', 'breeding.births.view'],
        ['POST', '/birth-orders', 'breeding.births.write'],
        ['POST', '/birth-orders/1/cancel', 'breeding.births.write'],
        ['POST', '/caravans/bulk-birth', 'breeding.births.write'],
        ['POST', '/paternity/confirmations', 'breeding.births.write'],
        ['POST', '/work-templates/par-01/process', 'breeding.births.write'],
        ['GET', '/weaning-orders', 'breeding.weaning.view'],
        ['GET', '/weaning-deviations', 'breeding.weaning.view'],
        ['POST', '/weaning-orders', 'breeding.weaning.write'],
        ['POST', '/weaning-orders/1/cancel', 'breeding.weaning.write'],
        ['POST', '/weaning-deviations/review', 'breeding.weaning.write'],
        ['POST', '/work-templates/dest-01/process', 'breeding.weaning.write'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->foreman = $this->member('encargado', SystemRole::FOREMAN);
        $this->outsider = $this->member('veterinario', SystemRole::VETERINARIAN);
    }

    public function test_the_foreman_holds_the_breeding_cycle_without_voiding(): void
    {
        $breeding = array_values(array_filter(PermissionCatalog::codes(), fn (string $code) => str_starts_with($code, 'breeding.')));
        $grantsOf = fn (string $role) => DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('roles.code', $role)
            ->where('permissions.code', 'like', 'breeding.%')
            ->pluck('permissions.code')
            ->all();

        $this->assertEqualsCanonicalizing($breeding, $grantsOf('OWNER'));
        $this->assertEqualsCanonicalizing(
            array_values(array_filter($breeding, fn (string $code) => !str_ends_with($code, '.void'))),
            $grantsOf('FOREMAN')
        );
        $this->assertSame([], $grantsOf('VETERINARIAN'));
    }

    public function test_a_member_without_breeding_permissions_is_kept_out(): void
    {
        foreach (self::GUARDED as [$method, $path, $permission]) {
            $response = $this->as($this->outsider, $method, $path)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->assertContains($permission, $response->json('permissions'), "{$method} {$path}");
        }
    }

    public function test_the_foreman_passes_every_route_but_voiding(): void
    {
        foreach (self::GUARDED as [$method, $path, $permission]) {
            $status = $this->as($this->foreman, $method, $path)->status();

            // Voiding an insemination or a started order is the owner's or the admin's.
            if ($permission === 'breeding.services.void') {
                $this->assertSame(403, $status);
            } else {
                // Empty payloads and fake ids fail validation or lookup: what matters is that the
                // permission middleware let the request through.
                $this->assertNotSame(403, $status, "{$method} {$path} answered 403 to the foreman");
            }
        }
    }

    public function test_the_owner_passes_every_breeding_route(): void
    {
        foreach (self::GUARDED as [$method, $path]) {
            $this->assertNotSame(403, $this->as($this->user, $method, $path)->status(), "{$method} {$path} answered 403 to the owner");
        }
    }

    public function test_bull_selectors_stay_open_and_exposure_alerts_are_sanitary(): void
    {
        foreach (['/service-orders/bull-locations', '/service-orders/busy-bulls', '/paternity/sire-options'] as $path) {
            $this->assertNotSame(403, $this->as($this->outsider, 'GET', $path)->status(), $path);
        }

        $this->as($this->foreman, 'GET', '/sanitary-exposure-alerts')
            ->assertForbidden()
            ->assertJsonPath('permissions', ['health.evaluations.view']);
        // The tacto screen still warns the foreman about exposed females.
        $this->assertNotSame(403, $this->as($this->foreman, 'POST', '/sanitary-exposure-alerts/open-for-females', ['female_ids' => [1]])->status());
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
