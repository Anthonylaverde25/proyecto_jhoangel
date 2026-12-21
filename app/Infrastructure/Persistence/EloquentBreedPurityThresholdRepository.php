<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Interfaces\IBreedPurityThresholdRepository;
use App\Core\ValueObjects\BreedPurityThreshold;
use Illuminate\Support\Facades\DB;

final class EloquentBreedPurityThresholdRepository implements IBreedPurityThresholdRepository
{
    public function forCompany(int $companyId): BreedPurityThreshold
    {
        $share = DB::table('companies')->where('id', $companyId)->value('breed_purity_threshold');

        // A value outside the four options (set by hand in the database) falls back to the default.
        return $share !== null && in_array((int) $share, BreedPurityThreshold::ALLOWED, true)
            ? new BreedPurityThreshold((int) $share)
            : new BreedPurityThreshold();
    }

    public function save(int $companyId, BreedPurityThreshold $threshold): void
    {
        DB::table('companies')->where('id', $companyId)->update(['breed_purity_threshold' => $threshold->share]);
    }
}
