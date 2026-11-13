<?php

declare(strict_types=1);

use App\Infrastructure\Access\AccessCatalogSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hacienda goes live on its routes. herd.weighings.void is dropped: a weighing is never deleted,
 * so the permission guarded nothing. Its role grants and single grants go with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $permissionId = DB::table('permissions')->where('code', 'herd.weighings.void')->value('id');

            if ($permissionId !== null) {
                DB::table('company_user_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('permission_role')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        });

        (new AccessCatalogSynchronizer())->sync();
    }

    public function down(): void
    {
        $submoduleId = DB::table('submodules')->where('code', 'herd.weighings')->value('id');

        if ($submoduleId === null || DB::table('permissions')->where('code', 'herd.weighings.void')->exists()) {
            return;
        }

        $now = now();
        $permissionId = DB::table('permissions')->insertGetId([
            'submodule_id' => $submoduleId,
            'action' => 'void',
            'code' => 'herd.weighings.void',
            'name' => 'Anular · Pesadas',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (DB::table('roles')->whereIn('code', ['OWNER', 'ADMIN'])->pluck('id') as $roleId) {
            DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
};
