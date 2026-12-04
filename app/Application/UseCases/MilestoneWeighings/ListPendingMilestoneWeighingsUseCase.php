<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

use App\Core\Enums\MilestoneWeighingStage;
use App\Core\Enums\WeighingMilestone;
use App\Core\Interfaces\IMilestoneWeighingRepository;
use App\Core\ValueObjects\MilestoneWeighingWindow;

/**
 * "Pesadas pendientes": the calves born or weaned without weight that are still in time, with how
 * late each one is. The expired ones are closed first, so the list only holds weights that can
 * still be taken.
 */
final class ListPendingMilestoneWeighingsUseCase
{
    public function __construct(
        private readonly IMilestoneWeighingRepository $milestones,
        private readonly ExpireMilestoneWeighingsUseCase $expire,
    ) {
    }

    /**
     * @return array{windows: array<string, array<string, mixed>>, counts: array<string, array<string, int>>, calves: list<array<string, mixed>>}
     */
    public function __invoke(int $companyId, ?WeighingMilestone $milestone = null, ?int $weaningOrderId = null, ?int $birthOrderId = null): array
    {
        ($this->expire)($companyId);

        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $windows = [];
        foreach (WeighingMilestone::cases() as $m) {
            $windows[$m->value] = $this->milestones->window($companyId, $m);
        }

        $counts = [];
        foreach (WeighingMilestone::cases() as $m) {
            $counts[$m->value] = array_fill_keys(array_map(static fn (MilestoneWeighingStage $s) => $s->value, MilestoneWeighingStage::cases()), 0);
            unset($counts[$m->value][MilestoneWeighingStage::EXPIRED->value]);
        }

        $calves = [];
        foreach ($this->milestones->pending($companyId, $milestone, $weaningOrderId, $birthOrderId) as $row) {
            /** @var MilestoneWeighingWindow $window */
            $window = $windows[$row['milestone']->value];
            $elapsed = MilestoneWeighingWindow::daysBetween($row['event_date'], $today);
            $stage = $window->stageFor($elapsed);
            $weighBy = (new \DateTimeImmutable($row['event_date']))->modify("+{$window->lastWarningDays} days")->format('Y-m-d');
            $counts[$row['milestone']->value][$stage->value]++;

            $calves[] = [
                'caravan_id' => $row['caravan_id'],
                'identification' => $row['identification'],
                'sex' => $row['sex'],
                'milestone' => $row['milestone']->value,
                'milestone_label' => $row['milestone']->label(),
                'event_date' => $row['event_date'],
                'elapsed_days' => max(0, $elapsed),
                'stage' => $stage->value,
                'stage_label' => $stage->label(),
                'weigh_by' => $weighBy,
                'days_left' => max(0, $window->lastWarningDays - $elapsed),
                'order_code' => $row['order_code'],
                'weaning_order_id' => $row['weaning_order_id'],
                'birth_order_id' => $row['birth_order_id'],
                'batch_id' => $row['batch_id'],
                'batch_name' => $row['batch_name'],
                'incident' => $row['incident_id'] === null ? null : [
                    'id' => $row['incident_id'],
                    'type' => $row['incident_type'],
                    'type_label' => \App\Core\Enums\MilestoneWeighingIncidentType::tryFrom((string) $row['incident_type'])?->label(),
                    'detail' => $row['incident_detail'],
                ],
            ];
        }

        // Most urgent first: the closest to losing the weight.
        usort($calves, static fn (array $a, array $b): int => $a['days_left'] <=> $b['days_left'] ?: strcmp($a['identification'], $b['identification']));

        return [
            'windows' => array_map(static fn (MilestoneWeighingWindow $w) => $w->toArray(), $windows),
            'counts' => $counts,
            'calves' => $calves,
        ];
    }
}
