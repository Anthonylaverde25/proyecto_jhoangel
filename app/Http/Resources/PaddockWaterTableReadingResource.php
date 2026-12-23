<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\PaddockWaterTableReadingEntity;

/** The readings of the water table of a paddock, each with what it changed since the one before. */
final class PaddockWaterTableReadingResource
{
    /**
     * @param list<PaddockWaterTableReadingEntity> $readings newest first
     * @return list<array<string, mixed>>
     */
    public static function rows(array $readings): array
    {
        return array_map(
            static fn (int $i): array => self::row($readings[$i], $readings[$i + 1] ?? null),
            array_keys($readings),
        );
    }

    /** @return array<string, mixed> */
    private static function row(PaddockWaterTableReadingEntity $reading, ?PaddockWaterTableReadingEntity $earlier): array
    {
        return [
            'id' => $reading->id,
            'paddock_id' => $reading->paddockId,
            'measured_on' => $reading->measuredOn,
            // Metres from the ground down to the water.
            'depth_m' => $reading->depthM,
            // Centimetres it rose since the reading before (negative: it went down); null in the first one.
            'rise_cm' => $earlier === null ? null : $reading->riseSinceCm($earlier),
            'previous_measured_on' => $earlier?->measuredOn,
            'notes' => $reading->notes,
        ];
    }
}
