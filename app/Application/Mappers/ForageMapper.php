<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\ForageEntity;
use App\Core\Enums\ForageFamily;
use App\Core\Enums\ForageLifeCycle;
use App\Models\Forage;

final class ForageMapper
{
    public static function toEntity(Forage $model): ForageEntity
    {
        return new ForageEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            code: $model->code !== null ? (string) $model->code : null,
            name: (string) $model->name,
            scientificName: $model->scientific_name !== null ? (string) $model->scientific_name : null,
            family: ForageFamily::from((string) $model->family),
            lifeCycle: ForageLifeCycle::from((string) $model->life_cycle),
            isActive: (bool) $model->is_active,
        );
    }

    /** @return array<string, mixed> */
    public static function toAttributes(ForageEntity $forage): array
    {
        return [
            'company_id' => $forage->companyId,
            'code' => $forage->code,
            'name' => $forage->name,
            'scientific_name' => $forage->scientificName,
            'family' => $forage->family->value,
            'life_cycle' => $forage->lifeCycle->value,
            'is_active' => $forage->isActive,
        ];
    }
}
