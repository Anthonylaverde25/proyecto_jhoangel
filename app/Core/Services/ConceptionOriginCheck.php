<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\OtherServiceExposure;

/**
 * A pregnant female that was with other bulls before her service: whether the months of the tacto
 * fit the service, the days before it or neither. Only the second is asked to the user; it uses the
 * same calculation and margin as the conception warning.
 */
final class ConceptionOriginCheck
{
    /**
     * The earlier exposure her months point to when they do not fit the service, or null: nothing
     * to ask (no months, they fit the service, or they fit nothing).
     *
     * @param array{from: string, until: string} $serviceWindow
     * @param list<OtherServiceExposure> $earlier
     */
    public static function earlierThatFits(string $diagnosisDate, ?float $months, array $serviceWindow, array $earlier): ?OtherServiceExposure
    {
        if ($months === null || DiagnosedConceptionCheck::evaluate($diagnosisDate, $months, $serviceWindow) === null) {
            return null;
        }

        // The latest one that fits: the closest to the service the tacto belongs to.
        $fits = null;
        foreach ($earlier as $exposure) {
            if (DiagnosedConceptionCheck::evaluate($diagnosisDate, $months, $exposure->window($diagnosisDate)) === null
                && ($fits === null || $exposure->from > $fits->from)) {
                $fits = $exposure;
            }
        }

        return $fits;
    }
}
