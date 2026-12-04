<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\CompanyEntity;
use App\Core\Enums\SystemRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read CompanyEntity $resource
 */
class CompanyResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->getId(),
            'name' => $this->resource->getName(),
            'renspa' => $this->resource->getRenspa(),
            'cuit' => $this->resource->getCuit(),
            'location' => $this->resource->getLocation(),
            'is_active' => $this->resource->isActive(),
            'role' => $this->resource->getRole(),
            'role_name' => SystemRole::tryFrom((string) $this->resource->getRole())?->label(),
            'employee_id' => $this->resource->getEmployeeId(),
            'permissions' => $this->resource->getPermissions(),
        ];
    }
}
