<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Core\Access\MembershipRules;
use App\Core\Access\PermissionSet;
use App\Core\Enums\SystemRole;
use App\Core\Exceptions\MembershipDomainException;
use PHPUnit\Framework\TestCase;

class MembershipRulesTest extends TestCase
{
    public function test_nobody_touches_an_equal_or_higher_rank_nor_themselves(): void
    {
        MembershipRules::assertCanManage(SystemRole::OWNER, SystemRole::ADMIN, false);
        MembershipRules::assertCanManage(SystemRole::ADMIN, SystemRole::FOREMAN, false);

        foreach ([
            [SystemRole::ADMIN, SystemRole::OWNER, false],
            [SystemRole::ADMIN, SystemRole::ADMIN, false],
            [SystemRole::OWNER, SystemRole::OWNER, false],
            [SystemRole::OWNER, SystemRole::FOREMAN, true],
            [SystemRole::OWNER, SystemRole::VETERINARIAN, false],
        ] as [$actor, $target, $self]) {
            try {
                MembershipRules::assertCanManage($actor, $target, $self);
                $this->fail("{$actor->value} should not manage {$target->value}");
            } catch (MembershipDomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_roles_are_assigned_below_the_own_rank_but_an_owner_may_name_a_co_owner(): void
    {
        $this->assertSame([SystemRole::OWNER, SystemRole::ADMIN, SystemRole::FOREMAN], MembershipRules::assignableBy(SystemRole::OWNER));
        $this->assertSame([SystemRole::FOREMAN], MembershipRules::assignableBy(SystemRole::ADMIN));
        $this->assertSame([], MembershipRules::assignableBy(SystemRole::FOREMAN));
    }

    public function test_a_grant_needs_the_permission_and_never_a_role_only_one(): void
    {
        $admin = new PermissionSet(['commercial.sales.view', 'settings.users.manage']);

        MembershipRules::assertCanGrant($admin, 'commercial.sales.view');

        foreach (['commercial.purchases.view', 'settings.users.manage', 'commercial.sales.approve'] as $code) {
            try {
                MembershipRules::assertCanGrant($admin, $code);
                $this->fail("{$code} should not be grantable");
            } catch (MembershipDomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
