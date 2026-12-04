<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\ServiceMethod;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\ICalvingHistory;
use App\Core\Services\PostpartumRestCheck;
use App\Core\ValueObjects\PostpartumRest;

/**
 * The postpartum rest of the females a service is about to take: which ones enter without the
 * recommended rest, when each one becomes fit, and the days of service left to her.
 *
 * Flagged females still enter. Only one that would not be fit before the service ends needs the
 * user's word; without it the service does not start.
 */
final class PostpartumRestReview
{
    public function __construct(private readonly ICalvingHistory $calvings)
    {
    }

    public function restDays(): int
    {
        return (int) config('livestock.service_order.postpartum_rest_days', PostpartumRestCheck::DEFAULT_REST_DAYS);
    }

    /**
     * @param int[] $femaleIds
     * @return list<array{caravan_id: int, identification: string, rest: PostpartumRest}>
     */
    public function review(array $femaleIds, ServiceMethod $method, string $startDate, ?string $endDate): array
    {
        // An insemination is a single day: the female must be fit on it.
        $until = $method === ServiceMethod::AI ? $startDate : $endDate;
        $flagged = [];

        foreach ($this->calvings->lastCalvings($femaleIds) as $caravanId => $calving) {
            $rest = PostpartumRestCheck::evaluate($calving['last_calving'], $startDate, $until, $this->restDays());
            if ($rest !== null) {
                $flagged[] = ['caravan_id' => (int) $caravanId, 'identification' => $calving['identification'], 'rest' => $rest];
            }
        }

        usort($flagged, static fn (array $a, array $b): int => strcmp($a['identification'], $b['identification']));

        return $flagged;
    }

    /**
     * @param list<array{caravan_id: int, identification: string, rest: PostpartumRest}> $flagged
     *
     * @throws ServiceOrderDomainException
     */
    public function assertAccepted(array $flagged, bool $acceptedByUser): void
    {
        if ($acceptedByUser) {
            return;
        }

        $notFit = array_values(array_filter($flagged, static fn (array $f): bool => !$f['rest']->reachesFitness()));
        if ($notFit !== []) {
            throw ServiceOrderDomainException::notRestedAfterCalving(array_column($notFit, 'identification'), $this->restDays());
        }
    }

    /**
     * One line for the result of starting or planning a service; null when nobody is flagged.
     *
     * @param list<array{caravan_id: int, identification: string, rest: PostpartumRest}> $flagged
     */
    public function warning(array $flagged, string $batchName): ?string
    {
        if ($flagged === []) {
            return null;
        }

        $fitLater = [];
        $notFit = [];
        foreach ($flagged as $female) {
            if ($female['rest']->reachesFitness()) {
                $fitLater[] = "{$female['identification']} (los cumple el " . self::short($female['rest']->fitFrom) . ')';
            } else {
                $notFit[] = $female['identification'];
            }
        }

        $parts = [];
        if ($fitLater !== []) {
            $parts[] = 'entran sin completar los ' . $this->restDays() . ' días de descanso después del parto: ' . implode(', ', $fitLater);
        }
        if ($notFit !== []) {
            $parts[] = 'no lo completan antes de que termine el servicio: ' . implode(', ', $notFit);
        }

        return "{$batchName}: " . implode('; ', $parts) . '.';
    }

    /**
     * @param list<array{caravan_id: int, identification: string, rest: PostpartumRest}> $flagged
     * @return list<array<string, mixed>>
     */
    public static function toArray(array $flagged): array
    {
        return array_map(static fn (array $f): array => [
            'caravan_id' => $f['caravan_id'],
            'identification' => $f['identification'],
            'status' => $f['rest']->status,
            'last_calving_date' => $f['rest']->lastCalving,
            'fit_from' => $f['rest']->fitFrom,
            'days_since_calving' => $f['rest']->daysSinceCalving,
            'useful_days' => $f['rest']->usefulDays,
        ], $flagged);
    }

    private static function short(string $date): string
    {
        return substr($date, 8, 2) . '/' . substr($date, 5, 2);
    }
}
