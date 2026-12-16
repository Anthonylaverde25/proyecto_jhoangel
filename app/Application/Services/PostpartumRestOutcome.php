<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Interfaces\ICalvingHistory;
use App\Core\Services\PostpartumRestCheck;
use App\Core\ValueObjects\ServiceOrderDiagnosisSummary;

/**
 * How the cows of a service order did at the tacto depending on their rest after calving: the
 * ones that entered with the rest completed against the ones that entered without it. Derived on
 * every read, nothing is stored and the batch is not split.
 *
 * Only cows are compared: a heifer has no rest to complete and her pregnancy rate is not a cow's,
 * so heifers are counted apart. The calving taken is the one before the service started, never one
 * the service itself produced. Females left with the bulls without planning it stay out: nobody
 * decided their rest.
 */
final class PostpartumRestOutcome
{
    /** Below this many diagnosed cows in a group the difference is not reliable. */
    public const SMALL_SAMPLE = 10;

    public function __construct(
        private readonly ICalvingHistory $calvings,
        private readonly PostpartumRestReview $review
    ) {
    }

    /**
     * @return array<string, mixed>|null Null when every cow entered with her rest completed.
     */
    public function compare(ServiceOrderEntity $order): ?array
    {
        $orderId = $order->getId();
        if ($orderId === null) {
            return null;
        }

        $start = $order->getActualStartDate() ?? $order->getPlannedStartDate();
        $restDays = $this->review->restDays();
        $femaleIds = $order->getRatedFemaleIds();
        $calvings = $this->calvings->calvingsBefore($femaleIds, $start, $orderId);

        $rested = [];
        $notRested = [];
        $withoutCalving = 0;
        foreach ($femaleIds as $femaleId) {
            $calving = $calvings[$femaleId] ?? null;
            if ($calving === null) {
                $withoutCalving++;
                continue;
            }

            $rest = PostpartumRestCheck::evaluate($calving['last_calving'], $start, null, $restDays);
            if ($rest === null) {
                $rested[] = $femaleId;
                continue;
            }

            $notRested[$femaleId] = [
                'caravan_id' => $femaleId,
                'identification' => $calving['identification'],
                'last_calving_date' => $rest->lastCalving,
                'days_since_calving' => $rest->daysSinceCalving,
                'missing_rest_days' => $restDays - $rest->daysSinceCalving,
            ];
        }

        if ($notRested === []) {
            return null;
        }

        $restedGroup = self::group($order->getDiagnosisSummaryFor($rested));
        $notRestedGroup = self::group($order->getDiagnosisSummaryFor(array_keys($notRested)));
        usort($notRested, static fn (array $a, array $b): int => strcmp($a['identification'], $b['identification']));

        return [
            'rest_days' => $restDays,
            'service_start' => $start,
            'rested' => [...$restedGroup, 'female_ids' => $rested],
            'not_rested' => [...$notRestedGroup, 'females' => $notRested],
            // Heifers and cows with no calving on record: out of the comparison.
            'without_previous_calving' => $withoutCalving,
            'small_sample' => min($restedGroup['diagnosed'], $notRestedGroup['diagnosed']) < self::SMALL_SAMPLE,
        ];
    }

    /**
     * @return array{cows: int, diagnosed: int, pregnant: int, empty: int, pending: int, pregnancy_rate: ?float}
     */
    private static function group(ServiceOrderDiagnosisSummary $summary): array
    {
        $tally = $summary->toArray();

        return [
            'cows' => (int) $tally['total'],
            'diagnosed' => (int) $tally['pregnant'] + (int) $tally['empty'],
            'pregnant' => (int) $tally['pregnant'],
            'empty' => (int) $tally['empty'],
            'pending' => (int) $tally['pending'],
            'pregnancy_rate' => $summary->pregnancyRate(),
        ];
    }
}
