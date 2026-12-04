<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

use App\Core\Enums\MilestoneWeighingStage;
use App\Core\Enums\MilestoneWeighingStatus;
use App\Core\Interfaces\IMilestoneWeighingRepository;
use App\Core\ValueObjects\MilestoneWeighingWindow;

/**
 * What a weighing of one animal on a given day would count as: the birth or weaning weight it is
 * still missing (and until which day), or a control because that weight was already lost. Lets an
 * AI channel say it before the user confirms the weighing.
 *
 * Only the animal's latest milestone counts (a weaned calf is no longer told about its birth
 * weight), and a lost one is told only for one more scale after it expired: later it is a plain
 * control and needs no warning.
 */
final class CaravanMilestoneWeighingUseCase
{
    public function __construct(private readonly IMilestoneWeighingRepository $milestones)
    {
    }

    /**
     * @return array{milestone: string, label: string, event_date: string, counts_until: string, elapsed_days: int, days_left: int, stage: string, stage_label: string, counts_as_milestone: bool}|null
     */
    public function __invoke(int $companyId, int $caravanId, string $date): ?array
    {
        $unweighed = $this->milestones->findLatest($companyId, $caravanId);
        if (
            $unweighed === null
            || $unweighed['status'] === MilestoneWeighingStatus::WEIGHED
            || $unweighed['event_date'] > substr($date, 0, 10)
        ) {
            return null;
        }

        $window = $this->milestones->window($companyId, $unweighed['milestone']);
        $elapsed = MilestoneWeighingWindow::daysBetween($unweighed['event_date'], $date);
        // Once expired it stays expired, even if the scale was widened afterwards.
        $stage = $unweighed['status'] === MilestoneWeighingStatus::EXPIRED
            ? MilestoneWeighingStage::EXPIRED
            : $window->stageFor($elapsed);

        if ($stage === MilestoneWeighingStage::EXPIRED && $elapsed > 2 * $window->lastWarningDays) {
            return null;
        }

        return [
            'milestone' => $unweighed['milestone']->value,
            'label' => $unweighed['milestone']->weightLabel(),
            'event_date' => $unweighed['event_date'],
            'counts_until' => (new \DateTimeImmutable($unweighed['event_date']))
                ->modify("+{$window->lastWarningDays} days")->format('Y-m-d'),
            'elapsed_days' => $elapsed,
            // 0 = the date asked is the last day it counts; negative once lost.
            'days_left' => $window->lastWarningDays - $elapsed,
            'stage' => $stage->value,
            'stage_label' => $stage->label(),
            'counts_as_milestone' => $stage->countsAsMilestone(),
        ];
    }
}
