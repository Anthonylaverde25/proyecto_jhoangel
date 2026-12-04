<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

/** Aggregator: the birth and weaning weights, their scales and their incidents. */
final class MilestoneWeighingUseCases
{
    public function __construct(
        public readonly ListPendingMilestoneWeighingsUseCase $pending,
        public readonly RecordMilestoneWeightsUseCase $record,
        public readonly MilestoneWeighingWindowsUseCase $windows,
        public readonly ExpireMilestoneWeighingsUseCase $expire,
        public readonly MilestoneWeighingIncidentsUseCase $incidents,
        public readonly CaravanMilestoneWeighingUseCase $caravan,
    ) {
    }
}
