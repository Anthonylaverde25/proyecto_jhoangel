<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

use App\Core\Enums\MilestoneWeighingIncidentType;
use App\Core\Interfaces\IMilestoneWeighingRepository;
use App\Core\ValueObjects\MilestoneWeighingWindow;
use Illuminate\Support\Facades\DB;

/**
 * Closes the milestones whose scale ran out without a weight: the birth or weaning weight of those
 * calves is lost. One incident per order says which calves, so somebody acknowledges it. Runs
 * daily, and before any list so nobody sees a stage that already expired.
 */
final class ExpireMilestoneWeighingsUseCase
{
    public function __construct(private readonly IMilestoneWeighingRepository $milestones)
    {
    }

    /** @return int how many milestones expired */
    public function __invoke(?int $companyId = null, ?string $today = null): int
    {
        $today ??= (new \DateTimeImmutable('today'))->format('Y-m-d');
        $windows = [];
        $groups = [];

        foreach ($this->milestones->pending($companyId) as $row) {
            $key = $row['company_id'] . '|' . $row['milestone']->value;
            $windows[$key] ??= $this->milestones->window($row['company_id'], $row['milestone']);
            $elapsed = MilestoneWeighingWindow::daysBetween($row['event_date'], $today);

            if ($windows[$key]->stageFor($elapsed)->countsAsMilestone()) {
                continue;
            }

            $groups[$key . '|' . ($row['weaning_order_id'] ?? '') . '|' . ($row['birth_order_id'] ?? '')][] = $row;
        }

        $expired = 0;
        foreach ($groups as $rows) {
            DB::transaction(function () use ($rows, $today, &$expired): void {
                $first = $rows[0];
                $milestone = $first['milestone'];
                $count = count($rows);
                $tags = implode(', ', array_column($rows, 'identification'));
                $where = $first['order_code'] !== null ? " de {$first['order_code']}" : '';
                $detail = "{$count} " . ($count === 1 ? 'cría' : 'crías') . "{$where} quedaron sin {$milestone->weightLabel()}: pasó el plazo sin pesarlas ({$tags}).";

                $incidentId = $this->milestones->createIncident(
                    $first['company_id'],
                    $milestone,
                    MilestoneWeighingIncidentType::EXPIRED,
                    $detail,
                    $first['weaning_order_id'],
                    $first['birth_order_id'],
                    null
                );
                $this->milestones->markExpired(array_column($rows, 'id'), $today, $incidentId);

                foreach (array_unique(array_filter(array_column($rows, 'incident_id'))) as $declared) {
                    $this->milestones->settleIncident((int) $declared);
                }
                $expired += $count;
            });
        }

        return $expired;
    }
}
