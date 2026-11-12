<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Core\Access\PermissionCatalog;
use App\Core\Access\PermissionSet;
use App\Core\Access\RoleMatrix;
use App\Core\Enums\SystemRole;
use PHPUnit\Framework\TestCase;

class PermissionSetTest extends TestCase
{
    public function test_any_action_implies_seeing_its_submodule(): void
    {
        $set = new PermissionSet(['commercial.sales.write', 'herd.orders.execute']);

        $this->assertTrue($set->has('commercial.sales.view'));
        $this->assertTrue($set->has('herd.orders.view'));
        $this->assertFalse($set->has('commercial.purchases.view'));
        $this->assertTrue($set->hasAny('commercial.purchases.view', 'commercial.sales.view'));
    }

    public function test_a_module_wildcard_expands_to_its_submodules_only(): void
    {
        $codes = PermissionCatalog::expand('commercial.*');

        $this->assertCount(10, $codes);
        $this->assertContains('commercial.customers.write', $codes);
        $this->assertNotContains('herd.orders.view', $codes);
        $this->assertSame(['herd.orders.view', 'herd.orders.execute'], PermissionCatalog::expand('herd.orders.*'));
    }

    public function test_an_unknown_code_in_the_matrix_fails_loudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PermissionCatalog::expand('commercial.sales.approve');
    }

    public function test_the_foreman_works_the_herd_without_voiding_configuring_or_commercial(): void
    {
        $codes = RoleMatrix::permissionsOf(SystemRole::FOREMAN);

        $this->assertCount(11, $codes);
        $this->assertContains('herd.orders.execute', $codes);
        $this->assertContains('herd.settings.view', $codes);
        $this->assertNotContains('herd.settings.write', $codes);
        $this->assertEmpty(array_filter($codes, fn (string $code) => str_starts_with($code, 'commercial.') || str_ends_with($code, '.void')));
        $this->assertSame(RoleMatrix::permissionsOf(SystemRole::OWNER), RoleMatrix::permissionsOf(SystemRole::ADMIN));
    }

    public function test_legacy_roles_never_map_upwards(): void
    {
        $this->assertSame(SystemRole::FOREMAN, SystemRole::fromLegacy('operator'));
        $this->assertSame(SystemRole::FOREMAN, SystemRole::fromLegacy('cualquiera'));
        $this->assertSame(SystemRole::OWNER, SystemRole::fromLegacy('owner'));
        $this->assertSame(SystemRole::VETERINARIAN, SystemRole::fromLegacy('veterinarian'));
    }
}
