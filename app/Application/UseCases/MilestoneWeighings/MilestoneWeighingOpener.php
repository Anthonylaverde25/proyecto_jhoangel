<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

use App\Core\Enums\MilestoneWeighingIncidentType;
use App\Core\Enums\MilestoneWeighingStatus;
use App\Core\Enums\WeighingMilestone;
use App\Core\Interfaces\IMilestoneWeighingRepository;

/**
 * Opens the birth or weaning weight of the calves of one event. The ones weighed then close at
 * once; the rest stay pending ("se pesa después"). When the operator declared a problem with the
 * weighing, it is raised once for the calves left without weight.
 */
final class MilestoneWeighingOpener
{
    public function __construct(private readonly IMilestoneWeighingRepository $milestones)
    {
    }

    /**
     * @param array<int, string> $tagByCaravanId every calf of the event
     * @param array{type: string, detail?: ?string}|null $declaredIncident
     * @return array{pending: list<int>, incident_id: ?int}
     */
    public function __invoke(
        int $companyId,
        WeighingMilestone $milestone,
        string $eventDate,
        array $tagByCaravanId,
        ?int $weaningOrderId = null,
        ?int $birthOrderId = null,
        ?array $declaredIncident = null,
        ?int $userId = null,
    ): array {
        $pending = [];
        foreach ($tagByCaravanId as $caravanId => $tag) {
            $status = $this->milestones->open($companyId, (int) $caravanId, $milestone, $eventDate, $weaningOrderId, $birthOrderId);
            if ($status === MilestoneWeighingStatus::PENDING) {
                $pending[] = (int) $caravanId;
            }
        }

        $incidentId = null;
        $type = $declaredIncident !== null ? MilestoneWeighingIncidentType::tryFrom((string) ($declaredIncident['type'] ?? '')) : null;

        if ($type !== null && $type !== MilestoneWeighingIncidentType::EXPIRED && $pending !== []) {
            $tags = array_map(static fn (int $id): string => $tagByCaravanId[$id], $pending);
            $extra = trim((string) ($declaredIncident['detail'] ?? ''));
            $count = count($pending);
            $detail = "{$type->label()}: {$count} " . ($count === 1 ? 'cría quedó' : 'crías quedaron') . " sin {$milestone->weightLabel()} ("
                . implode(', ', $tags) . ').' . ($extra !== '' ? " {$extra}" : '');

            $incidentId = $this->milestones->createIncident($companyId, $milestone, $type, $detail, $weaningOrderId, $birthOrderId, $userId);
            $this->milestones->attachIncident($incidentId, $milestone, $pending);
        }

        return ['pending' => $pending, 'incident_id' => $incidentId];
    }
}
