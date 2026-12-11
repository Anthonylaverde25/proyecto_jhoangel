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
 * Creates only what is missing: never touches a batch already operated.
 *     php artisan tenants:seed --class=PaddockMoveIntoServiceTestSeeder
 */
class PaddockMoveIntoServiceTestSeeder extends Seeder
{
    use WithoutModelEvents;

    /** batch => [paddock, tag prefix, days ago it entered] */
    public const BATCHES = [
        'Vacas del Este' => ['Potrero Este', 'VE', 3],
        'Vacas del Norte' => ['Potrero Norte', 'VN', 0],
    ];

    private const COWS = 8;

    public function run(): void
    {
        $company = Company::query()->orderBy('id')->first();
        if ($company === null) {
            return;
        }

        $companyId = (int) $company->id;
        app(ICompanyContext::class)->setCompanyId($companyId);

        foreach (self::BATCHES as $name => [$paddock, $prefix, $enteredDaysAgo]) {
            $this->seedBatch($companyId, $name, $paddock, $prefix, $enteredDaysAgo);
        }
    }

    private function seedBatch(int $companyId, string $name, string $paddock, string $prefix, int $enteredDaysAgo): void
    {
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

        $category = DB::table('animal_categories')->where('code', 'VACA')->value('id');
        $subcategory = DB::table('animal_subcategories')->where('code', 'RODEO_GENERAL')->value('id');
        $breed = DB::table('breeds')->orderBy('id')->value('id');

        for ($i = 1; $i <= self::COWS; $i++) {
            DB::table('caravans')->insert([
                'company_id' => $companyId,
                'batch_id' => $batchId,
                'batch_assigned_at' => now(),
                'identification' => sprintf('%s-%03d', $prefix, $i),
                'tagged_at' => '2023-03-15',
                'category_id' => $category,
                'subcategory_id' => $subcategory,
                'breed_id' => $breed,
                'sex' => 'H',
                'teeth' => 8,
                'is_breeding_eligible' => true,
                'entry_date' => '2023-03-15',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The batch keeps its head count stored: inserting caravans directly does not update it.
        DB::table('batches')->where('id', $batchId)->update(['caravans_count' => self::COWS]);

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

        $this->command?->info("PaddockMoveIntoServiceTestSeeder: «{$name}» con " . self::COWS . " vacas en el {$paddock}.");
    }
}
