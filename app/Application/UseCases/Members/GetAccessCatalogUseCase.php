<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Access\MembershipRules;
use App\Core\Access\PermissionCatalog;
use App\Core\Access\RoleMatrix;
use App\Core\Enums\SystemRole;

/**
 * What the permissions grid needs: modules, submodules and actions; what each role grants; which
 * roles the actor may assign and which permissions they may grant on their own.
 */
final class GetAccessCatalogUseCase
{
    public function __construct(private readonly MemberGuard $guard)
    {
    }

    /** @return array<string, mixed> */
    public function __invoke(): array
    {
        $actor = $this->guard->actor();
        $modules = [];

        foreach (PermissionCatalog::MODULES as $moduleCode => $module) {
            $submodules = [];
            foreach ($module['submodules'] as $submoduleCode => $submodule) {
                $submodules[] = [
                    'code' => "{$moduleCode}.{$submoduleCode}",
                    'name' => $submodule['name'],
                    'permissions' => array_map(fn (string $action) => [
                        'code' => "{$moduleCode}.{$submoduleCode}.{$action}",
                        'action' => $action,
                        'name' => PermissionCatalog::ACTION_NAMES[$action],
                    ], $submodule['actions']),
                ];
            }
            $modules[] = ['code' => $moduleCode, 'name' => $module['name'], 'submodules' => $submodules];
        }

        return [
            'modules' => $modules,
            'roles' => array_map(fn (SystemRole $role) => [
                'code' => $role->value,
                'name' => $role->label(),
                'rank' => $role->rank(),
                'permissions' => RoleMatrix::permissionsOf($role),
            ], SystemRole::cases()),
            'assignable_roles' => array_map(fn (SystemRole $role) => $role->value, MembershipRules::assignableBy($actor->role)),
            'grantable_permissions' => array_values(array_filter(
                PermissionCatalog::codes(),
                fn (string $code) => PermissionCatalog::isGrantable($code) && $actor->permissions->has($code)
            )),
        ];
    }
}
