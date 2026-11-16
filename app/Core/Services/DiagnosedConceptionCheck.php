<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\ConceptionOutsideService;
use DateTimeImmutable;

/**
 * Whether the months declared at a tacto fit the service: the conception they imply (tacto day
 * minus the months) must fall inside the days the female could conceive in the order.
 *
 * Months are declared in half months, so the figure is only good to about 15 days: within that
 * margin nothing is reported. Only declared months are checked; a stage alone is not a figure.
 */
final class DiagnosedConceptionCheck
{
    public const DAYS_PER_MONTH = 30.4375;
    public const TOLERANCE_DAYS = 15;

    /**
     * @param array{from: string, until: string} $serviceWindow
     */
    public static function evaluate(string $diagnosisDate, float $months, array $serviceWindow): ?ConceptionOutsideService
    {
        $tacto = new DateTimeImmutable(substr($diagnosisDate, 0, 10));
        $conception = $tacto->modify('-' . (int) round($months * self::DAYS_PER_MONTH) . ' days');
        $from = new DateTimeImmutable(substr($serviceWindow['from'], 0, 10));
        $until = new DateTimeImmutable(substr($serviceWindow['until'], 0, 10));

        if ($conception < $from) {
            $days = (int) $conception->diff($from)->days;

            return $days > self::TOLERANCE_DAYS
                ? new ConceptionOutsideService(ConceptionOutsideService::BEFORE, $months, $conception->format('Y-m-d'), $from->format('Y-m-d'), $days)
                : null;
        }

        if ($conception > $until) {
            $days = (int) $until->diff($conception)->days;

            return $days > self::TOLERANCE_DAYS
                ? new ConceptionOutsideService(ConceptionOutsideService::AFTER, $months, $conception->format('Y-m-d'), $until->format('Y-m-d'), $days)
                : null;
        }

        return null;
    }
}
