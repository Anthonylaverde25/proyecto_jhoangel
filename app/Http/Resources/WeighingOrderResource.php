<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\WeighingOrderHistoryEntity;
use App\Core\ValueObjects\CageGroupWeighing;
use App\Core\ValueObjects\CategoryAverageWeighing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read \App\Core\Entities\WeighingOrderEntity $resource
 */
class WeighingOrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $order = $this->resource;
        $average = $order->averageWeight();

        return [
            'id' => $order->getId(),
            'code' => $order->getCode(),
            'status' => $order->getStatus()->value,
            'status_label' => $order->getStatus()->label(),
            'is_open' => $order->getStatus()->isOpen(),
            'is_editable' => $order->getStatus()->isEditable(),
            'kind' => $order->getKind()->value,
            'mode' => $order->getMode()->value,
            'weighing_type' => $order->getType()->value,
            'weighing_type_name' => $order->getType()->label(),
            'batch_id' => $order->getBatchId(),
            'batch_name' => $order->getBatchName(),
            'paddock_id' => $order->getPaddockId(),
            'paddock_name' => $order->getPaddockName(),
            'shrunk_condition' => $order->getShrunkCondition()->value,
            'shrink_pct' => $order->getShrinkPct(),
            'weighing_date' => $order->getWeighingDate(),
            'weighing_time' => $order->getWeighingTime(),
            'planned_head_count' => $order->getPlannedHeadCount(),
            'weighed_count' => $order->weighedCount(),
            'total_heads' => $order->totalHeads(),
            'total_net_weight' => round($order->totalNetWeight(), 2),
            'average_weight' => $average !== null ? round($average, 2) : null,
            'entry' => $order->getMeasure()?->entry->value,
            'groups' => array_map(static fn (CageGroupWeighing $g): array => [
                'sequence' => $g->sequence,
                'batch_id' => $g->batchId,
                'batch_name' => $g->batchName,
                'category_id' => $g->categoryId,
                'category_name' => $g->categoryName,
                'sex' => $g->sex,
                'head_count' => $g->headCount,
                'gross_weight' => $g->grossWeight,
                'tare_weight' => $g->tareWeight,
                'net_weight' => round($g->netWeight(), 2),
                'average_weight' => round($g->averageWeight(), 2),
            ], $order->getMeasure()?->loads ?? []),
            'category_averages' => array_map(static fn (CategoryAverageWeighing $a): array => [
                'batch_id' => $a->batchId,
                'batch_name' => $a->batchName,
                'weighed_together' => $a->weighedTogether,
                'category_id' => $a->categoryId,
                'category_name' => $a->categoryName,
                'sex' => $a->sex,
                'label' => $a->label(),
                'head_count' => $a->headCount,
                'average_weight' => round($a->averageWeight, 2),
            ], $order->getMeasure()?->averagesByCategory() ?? []),
            'responsable' => $order->getResponsable(),
            'assignee' => $order->getEmployeeId() !== null ? [
                'id' => $order->getEmployeeId(),
                'name' => $order->getAssigneeName() ?? $order->getResponsable(),
            ] : null,
            'completed_by' => $order->getCompletedByEmployeeId() !== null ? [
                'id' => $order->getCompletedByEmployeeId(),
                'name' => $order->getCompletedByEmployeeName(),
            ] : null,
            'last_notified' => $order->getNotifiedAt() !== null && $order->getNotifiedEmployeeId() !== null ? [
                'employee' => [
                    'id' => $order->getNotifiedEmployeeId(),
                    'name' => $order->getNotifiedEmployeeName(),
                ],
                'at' => $order->getNotifiedAt()->format(DATE_ATOM),
            ] : null,
            'can_share_whatsapp' => $order->canShareWhatsApp(),
            'observations' => $order->getObservations(),
            'history' => array_map(static fn (WeighingOrderHistoryEntity $h): array => [
                'id' => $h->id,
                'from_status' => $h->fromStatus,
                'to_status' => $h->toStatus,
                'action_user' => $h->actionUserId !== null
                    ? ['id' => $h->actionUserId, 'name' => $h->actionUserName]
                    : null,
                'notes' => $h->notes,
                'metadata' => $h->metadata,
                'created_at' => $h->createdAt?->format(DATE_ATOM),
            ], $order->getHistory()),
            'created_at' => $order->getCreatedAt()?->format(DATE_ATOM),
        ];
    }
}
