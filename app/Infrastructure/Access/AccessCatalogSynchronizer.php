<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Core\Access\PermissionCatalog;
use App\Core\Access\RoleMatrix;
use App\Core\Enums\SystemRole;
use Illuminate\Support\Facades\DB;

/**
 * Copies PermissionCatalog and RoleMatrix into the tenant database. Idempotent: it creates what
 * is missing and refreshes names and order, but never deletes a module, a permission or a grant,
 * so it can run again on every migration that extends the catalog. Removing something is an
 * explicit migration of its own.
 */
final class AccessCatalogSynchronizer
{
    public function sync(): void
    {
        DB::transaction(function (): void {
            $this->syncCatalog();
            $this->syncRoles();
        });
    }

    private function syncCatalog(): void
    {
        $moduleOrder = 0;

        foreach (PermissionCatalog::MODULES as $moduleCode => $module) {
            $moduleId = $this->upsert('modules', ['code' => $moduleCode], [
                'name' => $module['name'],
                'sort_order' => ++$moduleOrder,
            ]);

            $submoduleOrder = 0;

            foreach ($module['submodules'] as $submoduleCode => $submodule) {
                $submoduleId = $this->upsert('submodules', ['code' => "{$moduleCode}.{$submoduleCode}"], [
                    'module_id' => $moduleId,
                    'name' => $submodule['name'],
                    'sort_order' => ++$submoduleOrder,
                ]);

                foreach ($submodule['actions'] as $action) {
                    $this->upsert('permissions', ['code' => "{$moduleCode}.{$submoduleCode}.{$action}"], [
                        'submodule_id' => $submoduleId,
                        'action' => $action,
                        'name' => PermissionCatalog::ACTION_NAMES[$action] . ' · ' . $submodule['name'],
                    ]);
                }
            }
        }
    }

    private function syncRoles(): void
    {
        $permissionIds = DB::table('permissions')->pluck('id', 'code');

        foreach (SystemRole::cases() as $role) {
            $roleId = $this->upsert('roles', ['code' => $role->value], [
                'name' => $role->label(),
                'rank' => $role->rank(),
                'is_system' => true,
            ]);

            $granted = DB::table('permission_role')->where('role_id', $roleId)->pluck('permission_id')->all();
            $now = now();

            $missing = collect(RoleMatrix::permissionsOf($role))
                ->map(fn (string $code) => (int) $permissionIds[$code])
                ->reject(fn (int $permissionId) => in_array($permissionId, $granted, false))
                ->map(fn (int $permissionId) => [
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->values()
                ->all();

            if ($missing !== []) {
                DB::table('permission_role')->insert($missing);
            }
        }
    }

    /**
     * @param array<string, mixed> $key
     * @param array<string, mixed> $values
     */
    private function upsert(string $table, array $key, array $values): int
    {
        $existing = DB::table($table)->where($key)->value('id');
        $now = now();

        if ($existing !== null) {
            DB::table($table)->where('id', $existing)->update([...$values, 'updated_at' => $now]);

            return (int) $existing;
        }

        return (int) DB::table($table)->insertGetId([...$key, ...$values, 'created_at' => $now, 'updated_at' => $now]);
    }
}
