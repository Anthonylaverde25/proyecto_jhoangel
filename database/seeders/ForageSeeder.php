<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\UseCases\Companies\BootstrapCompanyForagesUseCase;
use App\Models\Company;
use Illuminate\Database\Seeder;

/**
 * Base forages, annual and perennial, for every company. Seeding runs without model events, so the
 * company observer that does this on creation never fires here.
 */
class ForageSeeder extends Seeder
{
    public function run(BootstrapCompanyForagesUseCase $bootstrap): void
    {
        foreach (Company::query()->pluck('id') as $companyId) {
            $bootstrap((int) $companyId);
        }
    }
}
