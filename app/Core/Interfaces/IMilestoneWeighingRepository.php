<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Enums\MilestoneWeighingIncidentType;
use App\Core\Enums\MilestoneWeighingStage;
use App\Core\Enums\MilestoneWeighingStatus;
use App\Core\Enums\WeighingMilestone;
use App\Core\ValueObjects\MilestoneWeighingWindow;

/**
 * The birth and weaning weights of the calves, the company's scales and the problems raised
 * about them.
 */
interface IMilestoneWeighingRepository
{
    /** The company's scale, or the default when it never set one. */
    public function window(int $companyId, WeighingMilestone $milestone): MilestoneWeighingWindow;

    public function saveWindow(int $companyId, MilestoneWeighingWindow $window): void;

    /**
     * Opens the milestone of a calf at its birth or weaning. A weighing of the animal itself
     * dated that day or later closes it at once; otherwise it stays pending.
     */
    public function open(
        int $companyId,
        int $caravanId,
        WeighingMilestone $milestone,
        string $eventDate,
        ?int $weaningOrderId = null,
        ?int $birthOrderId = null,
    ): MilestoneWeighingStatus;

    /**
     * The pending milestone of an animal whose event happened on or before the date.
     *
     * @return array{id: int, company_id: int, milestone: WeighingMilestone, event_date: string, incident_id: ?int}|null
     */
    public function findPending(int $caravanId, string $onOrBefore): ?array;

    /**
     * The latest milestone of a company's animal, whatever its status. Null when it has none.
     *
     * @return array{id: int, milestone: WeighingMilestone, event_date: string, status: MilestoneWeighingStatus}|null
     */
    public function findLatest(int $companyId, int $caravanId): ?array;

    public function markWeighed(int $id, int $weightId, string $weighedOn, int $elapsedDays, MilestoneWeighingStage $stage): void;

    /**
     * Pending milestones of a company (or of every company) with what a list needs to show.
     *
     * @return list<array{id: int, company_id: int, caravan_id: int, identification: string, sex: ?string, milestone: WeighingMilestone, event_date: string, weaning_order_id: ?int, birth_order_id: ?int, order_code: ?string, batch_id: ?int, batch_name: ?string, incident_id: ?int, incident_type: ?string, incident_detail: ?string}>
     */
    public function pending(?int $companyId, ?WeighingMilestone $milestone = null, ?int $weaningOrderId = null, ?int $birthOrderId = null): array;

    /** @param list<int> $ids */
    public function markExpired(array $ids, string $expiredOn, ?int $expiryIncidentId): void;

    public function createIncident(
        int $companyId,
        WeighingMilestone $milestone,
        MilestoneWeighingIncidentType $type,
        string $detail,
        ?int $weaningOrderId,
        ?int $birthOrderId,
        ?int $raisedByUserId,
    ): int;

    /** @param list<int> $caravanIds the calves the declared problem is about */
    public function attachIncident(int $incidentId, WeighingMilestone $milestone, array $caravanIds): void;

    /** Resolves a declared problem by itself once none of its calves is pending any more. */
    public function settleIncident(int $incidentId): void;

    public function resolveIncident(int $id, int $companyId, string $resolution, ?int $userId): bool;

    /**
     * @return list<array{id: int, milestone: string, type: string, type_label: string, detail: string, status: string, resolution: ?string, order_code: ?string, weaning_order_id: ?int, birth_order_id: ?int, pending_count: int, created_at: string, resolved_at: ?string}>
     */
    public function incidents(int $companyId, ?string $status = null, ?int $weaningOrderId = null, ?int $birthOrderId = null): array;
}
