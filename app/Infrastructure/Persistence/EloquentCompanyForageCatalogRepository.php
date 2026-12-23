<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Catalogs\BaseForageCatalog;
use App\Core\Interfaces\ICompanyForageCatalogRepository;
use Illuminate\Support\Facades\DB;

class EloquentCompanyForageCatalogRepository implements ICompanyForageCatalogRepository
{
    public function seedBaseForages(int $companyId, BaseForageCatalog $catalog): void
    {
        DB::transaction(function () use ($companyId, $catalog) {
            $now = now();

            foreach ($catalog->forages() as $forage) {
                // The database compares names, so its collation decides what counts as a repeated one.
                $exists = DB::table('forages')->where('company_id', $companyId)
                    ->where(fn ($q) => $q->where('code', $forage['code'])->orWhere('name', $forage['name']))
                    ->exists();
                if ($exists) {
                    continue;
                }

                DB::table('forages')->insert([
                    'company_id' => $companyId,
                    'code' => $forage['code'],
                    'name' => $forage['name'],
                    'scientific_name' => $forage['scientific_name'],
                    'family' => $forage['family']->value,
                    'life_cycle' => $forage['life_cycle']->value,
                    'is_active' => $forage['is_active'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }
}
