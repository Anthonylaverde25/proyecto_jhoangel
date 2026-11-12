<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The OWNER (dueño) of the client in every company of the tenant, apart from the ADMIN test user.
 * Idempotent: creates what is missing and never changes an existing membership's role, so it can
 * run over a database already in use.
 */
class OwnerUserSeeder extends Seeder
{
    public const EMAIL = 'owner@example.com';
    private const PASSWORD = 'password123';

    public function run(): void
    {
        $user = User::firstOrCreate(
            ['email' => self::EMAIL],
            ['name' => 'Dueño de prueba', 'password' => Hash::make(self::PASSWORD)],
        );

        $roleId = RoleIds::of(SystemRole::OWNER);
        $now = now();

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $exists = DB::table('company_user')
                ->where('company_id', $companyId)
                ->where('user_id', $user->id)
                ->exists();

            if (!$exists) {
                DB::table('company_user')->insert([
                    'company_id' => $companyId,
                    'user_id' => $user->id,
                    'role_id' => $roleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
