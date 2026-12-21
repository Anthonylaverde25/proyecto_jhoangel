<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\CaravanWeightEntity;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Interfaces\ICaravanWeightRepository;
use App\Core\ValueObjects\WeightsAroundDay;
use App\Models\CaravanWeight;
use App\Models\WeighingType;
use App\Application\Mappers\CaravanWeightMapper;

class EloquentCaravanWeightRepository implements ICaravanWeightRepository
{
    public function save(CaravanWeightEntity $weight): CaravanWeightEntity
    {
        $model = $weight->getId() !== null ? CaravanWeight::find($weight->getId()) : null;
        $model = CaravanWeightMapper::toModel($weight, $this->typeId($weight->getType()), $model);
        $model->save();
        $model->load('weighingType');

        return CaravanWeightMapper::toEntity($model);
    }

    public function findCurrentByCaravanId(int $caravanId): ?CaravanWeightEntity
    {
        $model = CaravanWeight::with('weighingType')
            ->where('caravan_id', $caravanId)
            ->where('current', true)
            ->first();

        return $model ? CaravanWeightMapper::toEntity($model) : null;
    }

    public function findByCaravanId(int $caravanId): array
    {
        $models = CaravanWeight::with('weighingType')
            ->where('caravan_id', $caravanId)
            ->orderBy('weighing_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return $models->map(fn($model) => CaravanWeightMapper::toEntity($model))->toArray();
    }

    public function aroundDay(array $caravanIds, string $date): array
    {
        if ($caravanIds === []) {
            return [];
        }

        // Oldest first: the last row seen on each side of the day is the one that counts.
        return CaravanWeight::query()
            ->whereIn('caravan_id', $caravanIds)
            ->orderBy('weighing_date')
            ->orderBy('id')
            ->toBase()
            ->get(['caravan_id', 'weight', 'weighing_date'])
            ->groupBy('caravan_id')
            ->map(static function ($rows) use ($date): WeightsAroundDay {
                $day = static fn (object $row): string => substr((string) $row->weighing_date, 0, 10);
                $before = $rows->last(static fn (object $row): bool => $day($row) < $date);
                $sameDay = $rows->last(static fn (object $row): bool => $day($row) === $date);
                $after = $rows->last(static fn (object $row): bool => $day($row) > $date);

                return new WeightsAroundDay(
                    $before !== null ? (float) $before->weight : null,
                    $before !== null ? $day($before) : null,
                    $sameDay !== null ? round((float) $sameDay->weight, 2) : null,
                    $after !== null ? $day($after) : null,
                );
            })
            ->all();
    }

    public function markAllNonCurrentForCaravan(int $caravanId): void
    {
        CaravanWeight::where('caravan_id', $caravanId)
            ->update(['current' => false]);
    }

    public function retireBirthWeightAsCurrent(int $caravanId): void
    {
        $birthTypeId = \App\Models\WeighingType::idOf(\App\Core\Enums\WeighingTypeCode::BIRTH);

        CaravanWeight::where('caravan_id', $caravanId)
            ->where('current', true)
            ->where(fn ($query) => $query
                ->where('source', \App\Core\Enums\WeighingSource::BIRTH->value)
                ->when($birthTypeId > 0, fn ($q) => $q->orWhere('weighing_type_id', $birthTypeId)))
            ->update(['current' => false]);
    }

    public function hasWeighingAfter(int $caravanId, \DateTimeInterface $date): bool
    {
        return CaravanWeight::where('caravan_id', $caravanId)
            ->whereDate('weighing_date', '>', $date->format('Y-m-d'))
            ->exists();
    }

    /**
     * The catalog is seeded by migration, so a missing code is a broken database, not user input.
     */
    private function typeId(WeighingTypeCode $code): int
    {
        $id = WeighingType::where('code', $code->value)->value('id');

        if ($id === null) {
            throw new \RuntimeException("Weighing type {$code->value} is missing from the catalog.");
        }

        return (int) $id;
    }
}
