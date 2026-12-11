<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Interfaces\ICompanyContext;
use App\Models\Company;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The place review of a move: «Vacas del Este», 8 open cows grazing the Potrero Este. Rotating the
 * Potrero Norte with the bulls of its service to the Este asks what to do with them (add them to the
 * service or move them away). Creates only what is missing: never touches a batch already operated.
 *     php artisan tenants:seed --class=PaddockMoveIntoServiceTestSeeder
 */
class PaddockMoveIntoServiceTestSeeder extends Seeder
{
    use WithoutModelEvents;

    public const BATCH = 'Vacas del Este';
    public const PADDOCK = 'Potrero Este';
    private const COWS = 8;

    public function run(): void
    {
        $company = Company::query()->orderBy('id')->first();
        if ($company === null) {
            return;
        }

        $companyId = (int) $company->id;
        app(ICompanyContext::class)->setCompanyId($companyId);

        if (DB::table('batches')->where('company_id', $companyId)->where('name', self::BATCH)->exists()) {
            $this->command?->info('PaddockMoveIntoServiceTestSeeder: «' . self::BATCH . '» ya existe. Se omite.');

            return;
        }

        $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', self::PADDOCK)->value('id');
        if ($paddockId === null) {
            $this->command?->warn('PaddockMoveIntoServiceTestSeeder: falta el ' . self::PADDOCK . ' (semilla base). Se omite.');

            return;
        }

        $batchId = (int) DB::table('batches')->insertGetId([
            'company_id' => $companyId,
            'name' => self::BATCH,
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
                'identification' => sprintf('VE-%03d', $i),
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
            'entered_on' => now()->subDays(3)->toDateString(),
            'left_on' => null,
            'source' => 'MANUAL',
            'exit_source' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->command?->info('PaddockMoveIntoServiceTestSeeder: «' . self::BATCH . '» con ' . self::COWS . ' vacas en el ' . self::PADDOCK . '.');
    }
}
