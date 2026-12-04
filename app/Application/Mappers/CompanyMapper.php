<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\CompanyEntity;
use App\Models\Company;

class CompanyMapper
{
    /** @param string|null $roleCode the member's role code (OWNER, ADMIN…) when mapped from a membership */
    public static function toEntity(Company $model, ?string $roleCode = null, ?int $employeeId = null): CompanyEntity
    {
        return new CompanyEntity(
            id: $model->id,
            name: $model->name,
            renspa: $model->renspa,
            location: $model->location,
            isActive: (bool) $model->is_active,
            role: $roleCode,
            cuit: $model->cuit,
            employeeId: $employeeId
        );
    }
}
