<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\CompanyEntity;
use App\Core\Interfaces\ICompanyRepository;
use App\Models\User;
use App\Models\Company;
use App\Application\Mappers\CompanyMapper;
use Illuminate\Support\Facades\DB;

class EloquentCompanyRepository implements ICompanyRepository
{
    /**
     * @return CompanyEntity[]
     */
    public function getForUser(int $userId): array
    {
        $user = User::with('companies')->find($userId);

        if (!$user) {
            return [];
        }

        $roleCodes = DB::table('roles')->pluck('code', 'id');

        return $user->companies->map(function ($company) use ($roleCodes) {
            $employeeId = $company->pivot?->employee_id !== null ? (int) $company->pivot->employee_id : null;

            return CompanyMapper::toEntity($company, $roleCodes[$company->pivot?->role_id] ?? null, $employeeId);
        })->toArray();
    }

    public function findById(int $id): ?CompanyEntity
    {
        $model = Company::find($id);

        return $model ? CompanyMapper::toEntity($model) : null;
    }

    public function updateCuit(int $id, ?string $cuit): void
    {
        Company::whereKey($id)->first()?->fill(['cuit' => $cuit])->save();
    }
}
