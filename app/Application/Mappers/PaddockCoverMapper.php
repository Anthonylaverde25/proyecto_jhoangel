<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\PaddockCoverEntity;
use App\Core\Enums\ForageLifeCycle;
use App\Core\Enums\PaddockLandUse;
use App\Core\ValueObjects\CoverForage;
use App\Models\PaddockCoverForage;
use App\Models\PaddockForageCover;

final class PaddockCoverMapper
{
    /** Expects `coverForages.forage` loaded. */
    public static function toEntity(PaddockForageCover $model): PaddockCoverEntity
    {
        return new PaddockCoverEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            paddockId: (int) $model->paddock_id,
            landUse: PaddockLandUse::from((string) $model->land_use),
            startedOn: $model->started_on?->format('Y-m-d'),
            endedOn: $model->ended_on?->format('Y-m-d'),
            notes: $model->notes !== null ? (string) $model->notes : null,
            recordedByUserId: $model->recorded_by_user_id !== null ? (int) $model->recorded_by_user_id : null,
            forages: $model->coverForages
                ->sortBy('id')
                ->map(fn (PaddockCoverForage $row) => new CoverForage(
                    (int) $row->forage_id,
                    $row->sown_on?->format('Y-m-d'),
                    $row->forage?->name,
                    $row->forage !== null ? ForageLifeCycle::from((string) $row->forage->life_cycle) : null,
                ))
                ->values()
                ->all(),
        );
    }

    /** @return array<string, mixed> */
    public static function toAttributes(PaddockCoverEntity $cover): array
    {
        return [
            'company_id' => $cover->companyId,
            'paddock_id' => $cover->paddockId,
            'land_use' => $cover->landUse->value,
            'started_on' => $cover->startedOn,
            'ended_on' => $cover->endedOn,
            'notes' => $cover->notes,
            'recorded_by_user_id' => $cover->recordedByUserId,
        ];
    }
}
