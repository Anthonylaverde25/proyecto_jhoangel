<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\EmployeeEntity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property EmployeeEntity $resource */
final class EmployeeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $employee = $this->resource;

        return [
            'id' => $employee->id,
            'first_name' => $employee->firstName,
            'last_name' => $employee->lastName,
            'phone' => $employee->phone,
            'access' => $employee->hasAccess() ? [
                'email' => $employee->accessEmail,
                'role' => ['code' => $employee->accessRole?->value, 'name' => $employee->accessRole?->label()],
            ] : null,
        ];
    }
}
