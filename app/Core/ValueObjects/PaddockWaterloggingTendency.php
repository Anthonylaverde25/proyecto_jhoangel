<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\PaddockEntity;
use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Enums\PaddockEnvironment;

/**
 * Why a paddock may get waterlogged: the times it already was and the low land it has. It is read
 * from what was recorded, never stored nor asked. A paddock with neither has no tendency to tell.
 */
final readonly class PaddockWaterloggingTendency
{
    private const LOWLANDS = [PaddockEnvironment::LOWLAND, PaddockEnvironment::SWEET_LOWLAND, PaddockEnvironment::SALINE_LOWLAND];

    private function __construct(
        /** Times it was recorded under water, the current one included. */
        public int $times,
        /** First day of the oldest record; null when there is none. */
        public ?string $firstOn,
        /** Average days of the ones that ended; null when none did. */
        public ?int $averageDays,
        public bool $hasLowland,
        /** Share of the paddock that is low land; null when its hectares are not all known. */
        public ?int $lowlandPercent,
    ) {
    }

    /**
     * @param list<PaddockWaterloggingEntity> $waterloggings
     * @param list<PaddockEnvironmentArea> $environments
     */
    public static function of(PaddockEntity $paddock, array $waterloggings, array $environments): ?self
    {
        $lowlands = array_values(array_filter($environments, static fn (PaddockEnvironmentArea $e): bool => in_array($e->environment, self::LOWLANDS, true)));
        if ($waterloggings === [] && $lowlands === []) {
            return null;
        }

        $days = array_filter(array_map(static fn (PaddockWaterloggingEntity $w): ?int => $w->days(), $waterloggings), static fn (?int $d): bool => $d !== null);
        $starts = array_map(static fn (PaddockWaterloggingEntity $w): string => $w->startedOn, $waterloggings);

        return new self(
            count($waterloggings),
            $starts === [] ? null : min($starts),
            $days === [] ? null : (int) round(array_sum($days) / count($days)),
            $lowlands !== [],
            self::percent($lowlands, $paddock),
        );
    }

    /** @param list<PaddockEnvironmentArea> $lowlands */
    private static function percent(array $lowlands, PaddockEntity $paddock): ?int
    {
        $total = (float) $paddock->areaHa;
        $areas = array_map(static fn (PaddockEnvironmentArea $e): ?string => $e->areaHa, $lowlands);
        if ($lowlands === [] || $total <= 0 || in_array(null, $areas, true)) {
            return null;
        }

        return min(100, (int) round(array_sum(array_map('floatval', $areas)) * 100 / $total));
    }
}
