<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Interfaces\ICompanyContext;
use App\Models\Company;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The place review of a move: batches of open cows in the paddocks the bulls of a service may reach.
 *  - «Vacas del Este» (VE-001..008) in the Potrero Este: rotating the Potrero Norte with its service
 *    there asks about them; tried with «Sumarlo al servicio».
 *  - «Vacas del Norte» (VN-001..008) in the Potrero Norte: rotating the service back there asks
 *    about them; tried with «Mover el lote a otro potrero».
 *  - «Vacas con terneras» (VT-001..006 cows, VT-007..008 weaned heifer calves) in the Potrero Este:
 *    once added to the service, its two calves are asked about; tried with «Apartarlas a otro lote».
 *  - «Vacas con ternera» (VD-001..006 cows, VD-007 a weaned heifer calf) in the Potrero Norte: tried
 *    with «Dejarlas con los toros», which raises the unwanted-exposure incident.
 *  - «Vacas del Sur» (VS-001..005 cows, VS-006 a weaned heifer calf) in the Potrero Sur: moved on its
 *    own to where the bulls are, it joins the service and is asked only about its calf.
 *  - «Vaquillonas del Sur» (VQ-001..006 heifers) in the Potrero Sur: bulls let out there start a
 *    second service; rotated to where the other service is, both stay together (a juntada) and the
 *    heifers are warned about; rotated back, the two services split up.
 *  - «Vacas de reserva» (VR-001..004 cows) in the Potrero Norte: moved to a paddock with two services,
 *    the user chooses which one it joins.
 *  - «Vacas de la juntada» (VJ-001..005 cows) in the Potrero Sur: bulls let out there and rotated
 *    to a paddock with another service; then «Toros» of that paddock takes one bull out or ends the
 *    service, which asks whether the cows leave the paddock or stay with the other order's bulls.
 * Creates only what is missing: never touches a batch already operated.
 *     php artisan tenants:seed --class=PaddockMoveIntoServiceTestSeeder
 */
class PaddockMoveIntoServiceTestSeeder extends Seeder
{
    use WithoutModelEvents;

    /** batch => [paddock, tag prefix, days ago it entered, open females, weaned heifer calves, category of the females] */
    public const BATCHES = [
        'Vacas del Este' => ['Potrero Este', 'VE', 3, 8, 0],
        'Vacas del Norte' => ['Potrero Norte', 'VN', 0, 8, 0],
        'Vacas con terneras' => ['Potrero Este', 'VT', 0, 6, 2],
        'Vacas con ternera' => ['Potrero Norte', 'VD', 0, 6, 1],
        'Vacas del Sur' => ['Potrero Sur', 'VS', 0, 5, 1],
        'Vaquillonas del Sur' => ['Potrero Sur', 'VQ', 0, 6, 0, 'VAQUILLONA'],
        'Vacas de reserva' => ['Potrero Norte', 'VR', 0, 4, 0],
        'Vacas de la juntada' => ['Potrero Sur', 'VJ', 0, 5, 0],
    ];

    public function run(): void
    {
        $company = Company::query()->orderBy('id')->first();
        if ($company === null) {
            return;
        }

        $companyId = (int) $company->id;
        app(ICompanyContext::class)->setCompanyId($companyId);

        foreach (self::BATCHES as $name => $row) {
            [$paddock, $prefix, $enteredDaysAgo, $cows, $calves] = $row;
            $this->seedBatch($companyId, $name, $paddock, $prefix, $enteredDaysAgo, $cows, $calves, $row[5] ?? 'VACA');
        }
    }

    private function seedBatch(
        int $companyId,
        string $name,
        string $paddock,
        string $prefix,
        int $enteredDaysAgo,
        int $cows,
        int $calves,
        string $category = 'VACA',
    ): void {
        if (DB::table('batches')->where('company_id', $companyId)->where('name', $name)->exists()) {
            $this->command?->info("PaddockMoveIntoServiceTestSeeder: «{$name}» ya existe. Se omite.");

            return;
        }

        $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', $paddock)->value('id');
        if ($paddockId === null) {
            $this->command?->warn("PaddockMoveIntoServiceTestSeeder: falta el {$paddock} (semilla base). Se omite «{$name}».");

            return;
        }

        $batchId = (int) DB::table('batches')->insertGetId([
            'company_id' => $companyId,
            'name' => $name,
            'farm_id' => null,
            'observaciones' => 'Vacas vacías para probar la revisión del lugar al mover toros (escenario de prueba).',
            'activity_id' => DB::table('activities')->where('code', 'CRIA')->value('id'),
            'batch_type_id' => DB::table('batch_types')->where('code', 'OPERATIONAL')->value('id'),
            'is_confined' => false,
            'knows_to_eat' => false,
            'is_active' => true,
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $heifers = $category === 'VAQUILLONA';
        $cow = DB::table('animal_categories')->where('code', $category)->value('id');
        $calf = DB::table('animal_categories')->where('code', 'TERNERO')->value('id');
        $subcategory = DB::table('animal_subcategories')->where('code', $heifers ? 'REPOSICION' : 'RODEO_GENERAL')->value('id');
        $breed = DB::table('breeds')->orderBy('id')->value('id');

        $mothers = [];
        for ($i = 1; $i <= $cows + $calves; $i++) {
            $isCalf = $i > $cows;
            $id = (int) DB::table('caravans')->insertGetId([
                'company_id' => $companyId,
                'batch_id' => $batchId,
                'batch_assigned_at' => now(),
                'identification' => sprintf('%s-%03d', $prefix, $i),
                'tagged_at' => $isCalf ? '2025-09-10' : ($heifers ? '2024-10-01' : '2023-03-15'),
                'category_id' => $isCalf ? $calf : $cow,
                'subcategory_id' => $isCalf ? null : $subcategory,
                'breed_id' => $breed,
                'sex' => 'H',
                'teeth' => $isCalf ? 0 : ($heifers ? 2 : 8),
                'is_breeding_eligible' => true,
                'entry_date' => $isCalf ? '2025-09-10' : ($heifers ? '2024-10-01' : '2023-03-15'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (!$isCalf) {
                $mothers[] = $id;
                continue;
            }

            // A weaned heifer calf: not of a breeding category, so the bulls must not reach her.
            DB::table('caravan_lineage')->insert([
                'caravan_id' => $id,
                'mother_id' => $mothers[($i - $cows - 1) % count($mothers)],
                'birth_date' => '2025-09-10',
                'is_nursing' => false,
                'nursing_ended_at' => '2026-04-15',
                'nursing_end_reason' => 'WEANED',
                'weaning_type' => 'TRADITIONAL',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The batch keeps its head count stored: inserting caravans directly does not update it.
        DB::table('batches')->where('id', $batchId)->update(['caravans_count' => $cows + $calves]);

        DB::table('batch_paddock_stays')->insert([
            'company_id' => $companyId,
            'batch_id' => $batchId,
            'paddock_id' => (int) $paddockId,
            'entered_on' => now()->subDays($enteredDaysAgo)->toDateString(),
            'left_on' => null,
            'source' => 'MANUAL',
            'exit_source' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $calvesText = $calves === 1 ? '1 ternera' : "{$calves} terneras";
        $this->command?->info("PaddockMoveIntoServiceTestSeeder: «{$name}» con {$cows} vacas y {$calvesText} en el {$paddock}.");
    }
}
