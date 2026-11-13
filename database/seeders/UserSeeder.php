<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Limpiar tablas para permitir re-ejecución (idempotencia)
        if (DB::getDriverName() === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        } else {
            DB::statement('PRAGMA foreign_keys = OFF;');
        }

        DB::table('company_user_permissions')->delete();
        DB::table('company_user')->delete();
        DB::table('employees')->delete();
        DB::table('users')->delete();
        DB::table('companies')->delete();

        if (DB::getDriverName() === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        } else {
            DB::statement('PRAGMA foreign_keys = ON;');
        }

        // 1. Crear Hacienda Principal
        $company1Id = DB::table('companies')->insertGetId([
            'name' => 'Hacienda Principal',
            'renspa' => '01.02.03.0001',
            'cuit' => '30717000028',
            'location' => 'Ruta Nacional 5',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Crear Hacienda Secundaria
        $company2Id = DB::table('companies')->insertGetId([
            'name' => 'Hacienda Secundaria',
            'renspa' => '09.08.07.0002',
            'cuit' => '30717000036',
            'location' => 'Ruta Provincial 10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Crear al usuario Administrador
        $user = User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
        ]);

        // 4. Vincular al usuario con ambas empresas, como administrador (ADMIN). El dueño (OWNER)
        //    es otro usuario: OwnerUserSeeder.
        $adminRoleId = RoleIds::of(SystemRole::ADMIN);

        DB::table('company_user')->insert([
            [
                'company_id' => $company1Id,
                'user_id' => $user->id,
                'role_id' => $adminRoleId,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'company_id' => $company2Id,
                'user_id' => $user->id,
                'role_id' => $adminRoleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        ]);
    }
}
