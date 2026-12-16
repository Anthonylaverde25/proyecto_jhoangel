<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Interfaces\IMaleServiceAgeRepository;
use App\Core\ValueObjects\MaleServiceAge;
use Illuminate\Support\Facades\DB;

final class EloquentMaleServiceAgeRepository implements IMaleServiceAgeRepository
{
    public function forCompany(int $companyId): MaleServiceAge
    {
        $row = DB::table('companies')->where('id', $companyId)->first(['male_service_age_months', 'male_service_warning_months']);

        return $row === null
            ? new MaleServiceAge()
            : new MaleServiceAge((int) $row->male_service_age_months, (int) $row->male_service_warning_months);
    }

    public function save(int $companyId, MaleServiceAge $age): void
    {
        DB::table('companies')->where('id', $companyId)->update([
            'male_service_age_months' => $age->months,
            'male_service_warning_months' => $age->warningMonths,
        ]);
    }
}
