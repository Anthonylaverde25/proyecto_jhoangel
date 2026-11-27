<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Enums\GestationStage;
use DateTimeImmutable;

/**
 * Suggests a single candidate sire from an AI order (straws and optional repaso bulls) using the
 * declared gestation age (P8: ±10 days around estimated conception). Never confirms on its own
 * (ST1) and returns null whenever two or more candidates match (ST3).
 */
final class AiSireSuggestion
{
    public const TOLERANCE_DAYS = 10;

    /**
     * @param list<array{
     *     inseminated_on: string,
     *     semen_sire_id: int,
     *     sire_name: string,
     *     caravan_id: ?int,
     *     caravan_identification: ?string
     * }> $liveInseminations
     * @param list<array{id: int, identification: string, joined_at: ?string, retired_at: ?string}> $repasoBulls
     * @return array{
     *     type: string,
     *     id: ?int,
     *     semen_sire_id: ?int,
     *     label: string,
     *     reason: string,
     *     inseminated_on: ?string,
     *     estimated_conception_date: string
     * }|null
     */
    public static function suggest(
        string $diagnosisDate,
        ?float $gestationMonths,
        ?GestationStage $gestationStage,
        array $liveInseminations,
        array $repasoBulls
    ): ?array {
        $months = $gestationMonths ?? $gestationStage?->toDefaultMonths();
        if ($months === null) {
            return null;
        }

        $tacto = new DateTimeImmutable(substr($diagnosisDate, 0, 10));
        $conception = $tacto->modify('-' . (int) round($months * DiagnosedConceptionCheck::DAYS_PER_MONTH) . ' days');
        $conceptionDay = $conception->format('Y-m-d');

        // SG1: own-bull semen resolves to its caravan node so duplicate straws/services merge.
        $matchedInseminationSires = [];
        foreach ($liveInseminations as $ins) {
            $day = new DateTimeImmutable(substr($ins['inseminated_on'], 0, 10));
            $diffDays = (int) $conception->diff($day)->days;
            if ($diffDays > self::TOLERANCE_DAYS) {
                continue;
            }

            if ($ins['caravan_id'] !== null) {
                $key = "caravan:{$ins['caravan_id']}";
                $matchedInseminationSires[$key] = [
                    'type' => 'caravan',
                    'id' => (int) $ins['caravan_id'],
                    'semen_sire_id' => null,
                    'label' => $ins['caravan_identification'] ?? $ins['sire_name'],
                    'reason' => 'insemination_date',
                    'inseminated_on' => substr($ins['inseminated_on'], 0, 10),
                    'estimated_conception_date' => $conceptionDay,
                ];
            } else {
                $key = "sire:{$ins['semen_sire_id']}";
                $matchedInseminationSires[$key] = [
                    'type' => 'semen_sire',
                    'id' => null,
                    'semen_sire_id' => (int) $ins['semen_sire_id'],
                    'label' => $ins['sire_name'],
                    'reason' => 'insemination_date',
                    'inseminated_on' => substr($ins['inseminated_on'], 0, 10),
                    'estimated_conception_date' => $conceptionDay,
                ];
            }
        }

        if (count($matchedInseminationSires) === 1) {
            return array_values($matchedInseminationSires)[0];
        }
        if (count($matchedInseminationSires) > 1) {
            return null;
        }

        $matchedRepaso = [];
        foreach ($repasoBulls as $bull) {
            $joined = $bull['joined_at'] !== null ? substr($bull['joined_at'], 0, 10) : null;
            $retired = $bull['retired_at'] !== null ? substr($bull['retired_at'], 0, 10) : null;

            $afterJoin = $joined === null || $joined <= $conceptionDay;
            $beforeRetire = $retired === null || $retired >= $conceptionDay;
            if ($afterJoin && $beforeRetire) {
                $matchedRepaso[(int) $bull['id']] = [
                    'type' => 'caravan',
                    'id' => (int) $bull['id'],
                    'semen_sire_id' => null,
                    'label' => $bull['identification'],
                    'reason' => 'repaso_date',
                    'inseminated_on' => null,
                    'estimated_conception_date' => $conceptionDay,
                ];
            }
        }

        return count($matchedRepaso) === 1 ? array_values($matchedRepaso)[0] : null;
    }
}
