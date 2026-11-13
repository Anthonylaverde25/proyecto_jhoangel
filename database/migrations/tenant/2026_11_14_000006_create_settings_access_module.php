<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * The "Configuración" module (settings): one submodule per menu group of /settings.
 *
 * - The "Empresa" module becomes "Configuración": module `company` → `settings`, submodule
 *   `company.users` → `settings.users`, permission `company.users.manage` → `settings.users.manage`.
 *   Renamed in place, so the roles keep their grant.
 * - `herd.settings` (view, write) is removed: it moves to `settings.livestock`, which FOREMAN does
 *   not hold. Its role grants and single grants go with it.
 * - The synchronizer then adds `settings.company`, `settings.livestock` and `settings.supplies`
 *   and grants them to OWNER and ADMIN.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $this->renameUsersSubmodule('company', 'settings', 'Configuración');
            $this->dropSubmodule('herd.settings');
        });

        (new AccessCatalogSynchronizer())->sync();
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            foreach (['settings.company', 'settings.livestock', 'settings.supplies'] as $submodule) {
                $this->dropSubmodule($submodule);
            }

            $this->renameUsersSubmodule('settings', 'company', 'Empresa');
            $this->restoreHerdSettings();
        });
    }

    private function renameUsersSubmodule(string $from, string $to, string $moduleName): void
    {
        DB::table('modules')->where('code', $from)->update(['code' => $to, 'name' => $moduleName, 'updated_at' => now()]);
        DB::table('submodules')->where('code', "{$from}.users")->update(['code' => "{$to}.users", 'updated_at' => now()]);
        DB::table('permissions')->where('code', "{$from}.users.manage")->update(['code' => "{$to}.users.manage", 'updated_at' => now()]);
    }

    private function dropSubmodule(string $code): void
    {
        $submoduleId = DB::table('submodules')->where('code', $code)->value('id');

        if ($submoduleId === null) {
            return;
        }

        $permissionIds = DB::table('permissions')->where('submodule_id', $submoduleId)->pluck('id');

        DB::table('company_user_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
        DB::table('submodules')->where('id', $submoduleId)->delete();
    }

    /** The catalog as it was before this migration: herd.settings, view for FOREMAN. */
    private function restoreHerdSettings(): void
    {
        $herdId = DB::table('modules')->where('code', 'herd')->value('id');

        if ($herdId === null || DB::table('submodules')->where('code', 'herd.settings')->exists()) {
            return;
        }

        $now = now();
        $submoduleId = DB::table('submodules')->insertGetId([
            'module_id' => $herdId,
            'code' => 'herd.settings',
            'name' => 'Configuración',
            'sort_order' => (int) DB::table('submodules')->where('module_id', $herdId)->max('sort_order') + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $grants = ['view' => ['OWNER', 'ADMIN', 'FOREMAN'], 'write' => ['OWNER', 'ADMIN']];

        foreach ($grants as $action => $roles) {
            $permissionId = DB::table('permissions')->insertGetId([
                'submodule_id' => $submoduleId,
                'action' => $action,
                'code' => "herd.settings.{$action}",
                'name' => ($action === 'view' ? 'Ver' : 'Operar') . ' · Configuración',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach (DB::table('roles')->whereIn('code', $roles)->pluck('id') as $roleId) {
                DB::table('permission_role')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
};
