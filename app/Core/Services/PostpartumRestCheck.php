<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\PostpartumRest;
use DateTimeImmutable;

/**
 * Whether a female has rested long enough after her last calving to be served.
 *
 * The rest is measured against the service window, not against today: a cow that calved recently
 * becomes fit while the bull is still in the batch, so she is not left out, only flagged with the
 * days she has left. An insemination is one day: its window starts and ends on it.
 */
final class PostpartumRestCheck
{
    public const DEFAULT_REST_DAYS = 45;

    /**
     * @param ?string $lastCalving  Close of her last gestation ended in a calving (abortions excluded).
     * @param string  $serviceFrom  First day of the service.
     * @param ?string $serviceUntil Last day of the service; null when it has no planned end.
     * @return ?PostpartumRest      Null when nothing is to be said (never calved, or rested enough).
     */
    public static function evaluate(?string $lastCalving, string $serviceFrom, ?string $serviceUntil, int $restDays = self::DEFAULT_REST_DAYS): ?PostpartumRest
    {
        if ($lastCalving === null) {
            return null;
        }

        $calving = self::day($lastCalving);
        $fitFrom = $calving->modify("+{$restDays} days");
        $from = self::day($serviceFrom);

        if ($fitFrom <= $from) {
            return null;
        }

        $daysSinceCalving = $calving <= $from ? (int) $calving->diff($from)->days : 0;

        if ($serviceUntil === null) {
            return new PostpartumRest(PostpartumRest::FIT_DURING, $calving->format('Y-m-d'), $fitFrom->format('Y-m-d'), $daysSinceCalving, null);
        }

        $until = self::day($serviceUntil);
        if ($fitFrom > $until) {
            return new PostpartumRest(PostpartumRest::NOT_FIT_IN_SERVICE, $calving->format('Y-m-d'), $fitFrom->format('Y-m-d'), $daysSinceCalving, 0);
        }

        return new PostpartumRest(
            PostpartumRest::FIT_DURING,
            $calving->format('Y-m-d'),
            $fitFrom->format('Y-m-d'),
            $daysSinceCalving,
            (int) $fitFrom->diff($until)->days + 1
        );
    }

    private static function day(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($date, 0, 10));
    }
}
