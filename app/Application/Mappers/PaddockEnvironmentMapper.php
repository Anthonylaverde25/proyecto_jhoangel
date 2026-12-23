<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Enums\PaddockEnvironment;
use App\Core\ValueObjects\PaddockEnvironmentArea;
use App\Models\PaddockEnvironmentRecord;

final class PaddockEnvironmentMapper
{
    public static function toValueObject(PaddockEnvironmentRecord $model): PaddockEnvironmentArea
    {
        return new PaddockEnvironmentArea(
            PaddockEnvironment::from((string) $model->environment),
            $model->area_ha !== null ? number_format((float) $model->area_ha, 2, '.', '') : null,
        );
    }
}
