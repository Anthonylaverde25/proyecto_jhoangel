<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\CaravanWeightEntity;
use App\Core\ValueObjects\WeightsAroundDay;

/**
 * Soft checks for a weight, of one animal or the average of a group: a strange weight is usually a
 * typo or a misread scale, but it can be real, and the person entering it decides. Nothing here
 * blocks by itself.
 *
 * Shares its physical limits and daily rates with weighingSanity.ts in the SPA.
 */
final class WeighingSanityPolicy
{
    public const MIN_PHYSICAL_KG = 15.0;
    public const MAX_PHYSICAL_KG = 1200.0;
    public const MAX_DAILY_GAIN_KG = 2.5;
    public const MIN_DAILY_GAIN_KG = -1.5;

    private const SECONDS_PER_DAY = 86400;

    /**
     * @param CaravanWeightEntity|null $previous the last weighing dated before this one
     * @return list<string> most important first; empty when nothing is odd
     */
    public function warnings(float $weight, string $date, ?CaravanWeightEntity $previous): array
    {
        $warnings = array_values(array_filter([$this->outOfRange($weight)]));

        $dailyChange = $previous !== null ? self::dailyChange($weight, $date, $previous) : null;
        if ($dailyChange !== null && self::isUnlikely($dailyChange)) {
            $warnings[] = sprintf(
                'Pesó %s el %s y ahora %s: %s%s kg/día. Revisá la lectura.',
                self::kg($previous->getWeight()),
                $previous->getWeighingDate()->format('d/m/Y'),
                self::kg($weight),
                $dailyChange > 0 ? '+' : '',
                number_format($dailyChange, 1, ',', '.')
            );
        }

        return $warnings;
    }

    /**
     * The same checks for the average a whole group receives, against the history of its animals:
     * the change per day is the mean of theirs, since each was last weighed on its own day.
     *
     * @param list<WeightsAroundDay> $animals one per animal of the group
     * @return list<string> each naming the group, most important first
     */
    public function groupWarnings(string $group, float $average, string $date, array $animals): array
    {
        $warnings = array_values(array_filter([$this->outOfRange($average)]));

        $before = array_filter($animals, static fn (WeightsAroundDay $w): bool => $w->beforeKg !== null && $w->beforeDate !== null);
        if ($before !== []) {
            $change = self::mean(array_map(
                static fn (WeightsAroundDay $w): float => ($average - (float) $w->beforeKg) / max(1, self::daysBetween((string) $w->beforeDate, $date)),
                $before
            ));
            if (self::isUnlikely($change)) {
                $warnings[] = sprintf(
                    'pesaban %s (última pesada: %s) y ahora %s, %s%s kg/día. Revisá el número.',
                    self::kg(self::mean(array_map(static fn (WeightsAroundDay $w): float => (float) $w->beforeKg, $before))),
                    self::day(max(array_map(static fn (WeightsAroundDay $w): string => (string) $w->beforeDate, $before))),
                    self::kg($average),
                    $change > 0 ? '+' : '',
                    number_format($change, 1, ',', '.')
                );
            }
        }

        $sameDay = array_filter(array_map(static fn (WeightsAroundDay $w): ?float => $w->sameDayKg, $animals), static fn (?float $kg): bool => $kg !== null);
        if ($sameDay !== []) {
            $warnings[] = sprintf(
                'ya hay una pesada del %s con %s de promedio. Si registrás esta, aquella queda en el historial.',
                self::day($date),
                self::kg(self::mean($sameDay))
            );
        }

        $after = array_filter(array_map(static fn (WeightsAroundDay $w): ?string => $w->afterDate, $animals));
        if ($after !== []) {
            $which = count($after) === count($animals) ? '' : sprintf(' en %d de %d cabezas', count($after), count($animals));
            $warnings[] = sprintf(
                'ya hay una pesada posterior, del %s%s: esta entra al historial y ahí el peso actual no cambia.',
                self::day(max($after)),
                $which
            );
        }

        return array_map(static fn (string $warning): string => "{$group}: {$warning}", $warnings);
    }

    /** Another weight of the same day: how a mistake is corrected, so it is asked and not refused. */
    public function sameDayWarning(CaravanWeightEntity $sameDay): string
    {
        return sprintf(
            'Ya hay un pesaje de %s del %s. Si registrás este, aquel queda en el historial.',
            self::kg($sameDay->getWeight()),
            $sameDay->getWeighingDate()->format('d/m/Y')
        );
    }

    /** Kg per day since an earlier weighing; null when no time passed between them. */
    public static function dailyChange(float $weight, string $date, CaravanWeightEntity $previous): ?float
    {
        $days = self::daysBetween($previous->getWeighingDate()->format('Y-m-d'), $date);

        return $days > 0 ? ($weight - $previous->getWeight()) / $days : null;
    }

    private function outOfRange(float $weight): ?string
    {
        if ($weight >= self::MIN_PHYSICAL_KG && $weight <= self::MAX_PHYSICAL_KG) {
            return null;
        }

        return sprintf(
            '%s está fuera de lo posible para un bovino (%d a %d kg). Revisá la balanza o el tipeo.',
            self::kg($weight),
            self::MIN_PHYSICAL_KG,
            self::MAX_PHYSICAL_KG
        );
    }

    private static function isUnlikely(float $dailyChange): bool
    {
        return $dailyChange > self::MAX_DAILY_GAIN_KG || $dailyChange < self::MIN_DAILY_GAIN_KG;
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) round(
            ((new \DateTimeImmutable($to))->getTimestamp() - (new \DateTimeImmutable($from))->getTimestamp()) / self::SECONDS_PER_DAY
        );
    }

    /** @param non-empty-array<float> $values */
    private static function mean(array $values): float
    {
        return array_sum($values) / count($values);
    }

    private static function day(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('d/m/Y');
    }

    private static function kg(float $value): string
    {
        $text = number_format($value, 1, ',', '.');

        return (str_ends_with($text, ',0') ? substr($text, 0, -2) : $text) . ' kg';
    }
}
