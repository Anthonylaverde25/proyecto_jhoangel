<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Every staff access (any role but VETERINARIAN, who is external) gets its employee in that
 * company, with sample data. Running it again over a database already in use links new accesses,
 * syncs the seeded sample accounts in PEOPLE, and leaves all other employees untouched.
 */
class StaffEmployeeSeeder extends Seeder
{
    /** Sample people for the seeded accounts; any other account splits its name. */
    private const PEOPLE = [
        'test@example.com' => ['Administrador', 'De Prueba', '+54 9 11 5555-0001'],
        OwnerUserSeeder::EMAIL => ['Dueño', 'De Prueba', '+54 9 11 5555-0002'],
        'anthonylaverde1994@gmail.com' => ['Encargado', 'De Prueba', '+5491138765700'],
        ForemanUserSeeder::TEST_EMAIL => ['Encargado', 'De Campo', '+54 9 11 5555-0003'],
    ];

    public function run(): void
    {
        $accesses = DB::table('company_user')
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->where('company_user.role_id', '!=', RoleIds::of(SystemRole::VETERINARIAN))
            ->orderBy('company_user.id')
            ->get([
                'company_user.id',
                'company_user.company_id',
                'company_user.employee_id',
                'users.name',
                'users.email',
            ]);

        $unlinkedIndex = 0;

        foreach ($accesses as $access) {
            $now = now();

            if ($access->employee_id !== null) {
                if (isset(self::PEOPLE[$access->email])) {
                    [$firstName, $lastName, $phone] = self::PEOPLE[$access->email];

                    DB::table('employees')
                        ->where('id', $access->employee_id)
                        ->update([
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'phone' => $phone,
                            'updated_at' => $now,
                        ]);
                }

                continue;
            }

            [$firstName, $lastName, $phone] = self::PEOPLE[$access->email]
                ?? $this->fromName((string) $access->name, $unlinkedIndex);
            $unlinkedIndex++;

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
