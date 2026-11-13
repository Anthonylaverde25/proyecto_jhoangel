<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Every staff access (any role but VETERINARIAN, who is external) gets its employee in that
 * company, with sample data. Only creates what is missing: running it again over a database
 * already in use links the new accesses and leaves the rest untouched.
 */
class StaffEmployeeSeeder extends Seeder
{
    /** Sample people for the seeded accounts; any other account splits its name. */
    private const PEOPLE = [
        'test@example.com' => ['Administrador', 'De Prueba', '+54 9 11 5555-0001'],
        OwnerUserSeeder::EMAIL => ['Dueño', 'De Prueba', '+54 9 11 5555-0002'],
        'anthonylaverde1994@gmail.com' => ['Encargado', 'De Prueba', '+54 9 11 5555-0003'],
    ];

    public function run(): void
    {
        $accesses = DB::table('company_user')
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->whereNull('company_user.employee_id')
            ->where('company_user.role_id', '!=', RoleIds::of(SystemRole::VETERINARIAN))
            ->orderBy('company_user.id')
            ->get(['company_user.id', 'company_user.company_id', 'users.name', 'users.email']);

        foreach ($accesses as $index => $access) {
            [$firstName, $lastName, $phone] = self::PEOPLE[$access->email] ?? $this->fromName((string) $access->name, $index);
            $now = now();

            $employeeId = DB::table('employees')->insertGetId([
                'company_id' => $access->company_id,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'phone' => $phone,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('company_user')->where('id', $access->id)->update(['employee_id' => $employeeId]);
        }
    }

    /** @return array{string, string, string} */
    private function fromName(string $name, int $index): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [];

        return [
            $parts[0] ?? 'Sin nombre',
            $parts[1] ?? '-',
            sprintf('+54 9 11 5555-%04d', 100 + $index),
        ];
    }
}
