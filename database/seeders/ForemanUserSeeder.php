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
    /** Only for trying the permissions: nobody uses it day to day, so its role stays FOREMAN. */
    public const TEST_EMAIL = 'foreman@example.com';

    /** email => [name, password] */
    private const FOREMEN = [
        'anthonylaverde1994@gmail.com' => ['Encargado de prueba', 'Laverde25'],
        self::TEST_EMAIL => ['Encargado de campo', 'password123'],
    ];

    public function run(): void
    {
        if (!app()->environment('local')) {
            return;
        }

        $roleId = RoleIds::of(SystemRole::FOREMAN);

        foreach (self::FOREMEN as $email => [$name, $password]) {
            $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => Hash::make($password)]);
            $this->addToEveryCompany((int) $user->id, $roleId);
        }
    }

    private function addToEveryCompany(int $userId, int $roleId): void
    {
        $now = now();

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $exists = DB::table('company_user')
                ->where('company_id', $companyId)
                ->where('user_id', $userId)
                ->exists();

            if (!$exists) {
                DB::table('company_user')->insert([
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'role_id' => $roleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
