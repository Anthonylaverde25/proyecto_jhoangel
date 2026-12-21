<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\ServiceOrderEntity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read ServiceOrderEntity $resource
 */
class ServiceOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                   => $this->resource->getId(),
            'company_id'           => $this->resource->getCompanyId(),
            // How a person names the order's batches ("Vientres 1 + Vientres 2") and every batch it
            // serves or served, with its dates (P17): an order has no batch of its own.
            'batch_name'           => $this->resource->getServedBatchesLabel(),
            'batches'              => $this->resource->getServedBatches(),
            'code'                 => $this->resource->getCode(),
            'status'               => $this->resource->getStatus()->value,
            // Service ended (its last females left) with the bulls still there: until a withdrawal or a new order.
            'bulls_left_alone'     => $this->resource->getBullsLeftAlone(),
            'kind'                 => $this->resource->getKind()->value,
            'is_unplanned'         => $this->resource->isUnplanned(),
            'requested_by_user_id' => $this->resource->getRequestedByUserId(),
            'assignee'             => $this->resource->getEmployeeId() !== null ? [
                'id'   => $this->resource->getEmployeeId(),
                'name' => $this->resource->getAssigneeName(),
            ] : null,
            'completed_by'         => $this->resource->getCompletedByEmployeeId() !== null ? [
                'id'   => $this->resource->getCompletedByEmployeeId(),
                'name' => $this->resource->getCompletedByEmployeeName(),
            ] : null,
            'last_notified'        => $this->resource->getNotifiedAt() !== null && $this->resource->getNotifiedEmployeeId() !== null ? [
                'employee' => [
                    'id'   => $this->resource->getNotifiedEmployeeId(),
                    'name' => $this->resource->getNotifiedEmployeeName(),
                ],
                'at' => $this->resource->getNotifiedAt()->format(DATE_ATOM),
            ] : null,
            'can_share_whatsapp'   => $this->resource->canShareWhatsApp(),
            'reviewed_by_user_id'  => $this->resource->getReviewedByUserId(),
            'approved_by_user_id'  => $this->resource->getApprovedByUserId(),
            'reviewed_at'          => $this->resource->getReviewedAt()?->format('Y-m-d H:i:s'),
            'approved_at'          => $this->resource->getApprovedAt()?->format('Y-m-d H:i:s'),
            'executed_at'          => $this->resource->getExecutedAt()?->format('Y-m-d H:i:s'),
            'planned_start_date'   => $this->resource->getPlannedStartDate(),
            'planned_end_date'     => $this->resource->getPlannedEndDate(),
            'actual_start_date'    => $this->resource->getActualStartDate(),
            'actual_end_date'      => $this->resource->getActualEndDate(),
            'diagnosis_completed_at' => $this->resource->getDiagnosisCompletedAt(),
            'suggested_diagnosis_date' => $this->resource->getSuggestedDiagnosisDate(),
            'parent_service_order_id' => $this->resource->getParentServiceOrderId(),
            // Computed from the current verdict of every female; provisional empties count as pending.
            'diagnosis_summary'    => $this->resource->getDiagnosisSummary()->toArray(),
            // What would still be missing to close the order today.
            'pending_if_closed_today' => $this->resource->getDiagnosisSummary(date('Y-m-d'))->pendingCount(),
            'target_bull_ratio'    => $this->resource->getTargetBullRatio(),
            'final_pregnancy_rate' => $this->resource->getFinalPregnancyRate(),
            'observations'         => $this->resource->getObservations(),
            'rejection_reason'     => $this->resource->getRejectionReason(),
            'male_caravan_ids'        => $this->resource->getMaleCaravanIds(),
            'active_male_caravan_ids' => $this->resource->getActiveMaleCaravanIds(),
            'all_male_caravan_ids'    => $this->resource->getAllMaleCaravanIds(),
            'female_caravan_ids'      => $this->resource->getFemaleCaravanIds(),
            // Exposure window of each female: entries and exits while the service ran.
            'female_exposures'        => $this->resource->getFemaleExposures(),
            'male_details'            => $this->resource->getMaleDetails(),
            'bull_replacements'       => $this->resource->getBullReplacements(),
            'service_method'            => $this->resource->getServiceMethod()->value,
            // AI only (semen S-B): inseminated, not inseminated and repaso bulls, derived.
            'insemination_summary'      => $this->resource->getInseminationSummary(),
            'service_type'              => $this->resource->getServiceType(),
            'is_controlled_service'     => $this->resource->isControlledService(),
            'female_sire_assignments'   => $this->resource->getFemaleSireAssignments(),
            'history'              => ServiceOrderHistoryResource::collection($this->resource->getHistory()),
            'created_at'           => $this->resource->getCreatedAt()?->format('Y-m-d H:i:s'),
            'updated_at'           => $this->resource->getUpdatedAt()?->format('Y-m-d H:i:s'),
        ];
    }
}
