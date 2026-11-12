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
 * Development only: a FOREMAN (encargado) member in every company of the tenant, to try the
 * permissions from the other side. Idempotent: creates what is missing and never demotes or
 * promotes an existing membership. The password is written here, so it never runs outside the
 * local environment.
 */
class ForemanUserSeeder extends Seeder
{
    private const EMAIL = 'anthonylaverde1994@gmail.com';
    private const PASSWORD = 'Laverde25';

    public function run(): void
    {
        if (!app()->environment('local')) {
            return;
        }

        $user = User::firstOrCreate(
            ['email' => self::EMAIL],
            ['name' => 'Encargado de prueba', 'password' => Hash::make(self::PASSWORD)],
        );

        $roleId = RoleIds::of(SystemRole::FOREMAN);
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
