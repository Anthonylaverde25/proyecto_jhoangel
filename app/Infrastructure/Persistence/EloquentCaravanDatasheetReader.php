<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\GestationEntity;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Enums\GestationStage;
use App\Core\Enums\ShrunkCondition;
use App\Core\Enums\WeighingMethod;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Interfaces\ICaravanDatasheetReader;
use App\Core\ValueObjects\SireEntry;
use App\Models\BullHealthEvaluation;
use App\Models\Caravan;
use App\Models\CaravanBodyCondition;
use App\Models\CaravanCategoryChange;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use App\Models\CaravanMovement;
use App\Models\CaravanWeight;
use App\Models\VeterinaryDiagnosis;

/**
 * Eloquent implementation of ICaravanDatasheetReader.
 * Every sub-query is explicitly scoped to $caravanId and $companyId to prevent cross-company IDOR.
 */
final class EloquentCaravanDatasheetReader implements ICaravanDatasheetReader
{
    public function readSections(
        int $caravanId,
        int $companyId,
        ?int $motherId,
        ?int $fatherId,
        bool $canViewWeights,
        bool $canViewHealth,
        bool $canViewBreeding
    ): array {
        return [
            'weights' => $canViewWeights ? $this->readWeights($caravanId, $companyId) : [],
            'gestations_history' => $canViewBreeding ? $this->readGestationsHistory($caravanId, $companyId) : [],
            'bull_evaluations' => $canViewBreeding ? $this->readBullEvaluations($caravanId, $companyId) : [],
            'body_conditions' => $canViewHealth ? $this->readBodyConditions($caravanId, $companyId) : [],
            'diagnoses' => $canViewHealth ? $this->readDiagnoses($caravanId, $companyId) : [],
            'mother' => $this->readParent($motherId, $companyId),
            'father' => $this->readParent($fatherId, $companyId),
            'offspring' => $this->readOffspring($caravanId, $companyId),
            'movements' => $this->readMovements($caravanId, $companyId),
            'category_changes' => $this->readCategoryChanges($caravanId, $companyId),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readWeights(int $caravanId, int $companyId): array
    {
        // Order chronologically first to compute diff_prev accurately, then reverse to newest-first.
        $rows = CaravanWeight::withoutGlobalScopes()
            ->with('weighingType')
            ->where('caravan_id', $caravanId)
            ->whereHas('caravan', fn ($q) => $q->withoutGlobalScopes()->where('company_id', $companyId))
            ->orderBy('weighing_date')
            ->orderBy('id')
            ->get();

        $chronological = [];
        $previousWeight = null;

        foreach ($rows as $row) {
            $typeCode = WeighingTypeCode::tryFrom((string) ($row->weighingType?->code ?? '')) ?? WeighingTypeCode::CONTROL;
            $method = $row->method ? (WeighingMethod::tryFrom((string) $row->method) ?? WeighingMethod::INDIVIDUAL) : WeighingMethod::INDIVIDUAL;
            $shrunk = $row->shrunk_condition ? (ShrunkCondition::tryFrom((string) $row->shrunk_condition) ?? ShrunkCondition::FULL_WEIGHT) : ShrunkCondition::FULL_WEIGHT;
            $weight = (float) $row->weight;
            $diffPrev = $previousWeight !== null ? round($weight - $previousWeight, 2) : null;
            $previousWeight = $weight;

            $chronological[] = [
                'id' => (int) $row->id,
                'date' => $row->weighing_date instanceof \DateTimeInterface
                    ? $row->weighing_date->format('Y-m-d')
                    : substr((string) $row->weighing_date, 0, 10),
                'weight' => $weight,
                'diff_prev' => $diffPrev,
                'weighing_type' => $typeCode->label(),
                'method' => $method->value,
                'shrunk_condition' => $shrunk->value,
                'shrink_pct' => $row->shrink_pct !== null ? (float) $row->shrink_pct : null,
                'affects_adpv' => $typeCode->affectsAdpv(),
                'notes' => $row->notes,
            ];
        }

        return array_reverse($chronological);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readGestationsHistory(int $caravanId, int $companyId): array
    {
        $rows = CaravanGestation::withoutGlobalScopes()
            ->with(['sires:id,identification', 'semenSires:id,name', 'lossReason:id,code,name'])
            ->where('caravan_id', $caravanId)
            ->whereHas('caravan', fn ($q) => $q->withoutGlobalScopes()->where('company_id', $companyId))
            ->orderByDesc('is_current')
            ->orderByRaw('COALESCE(end_date, start_date, created_at) DESC')
            ->orderByDesc('id')
            ->get();

        $items = [];
        foreach ($rows as $row) {
            $sires = $row->sires->map(fn (Caravan $sire) => [
                'id' => (int) $sire->id,
                'semen_sire_id' => null,
                'identification' => $sire->identification,
                'is_confirmed' => (bool) ($sire->pivot->is_confirmed ?? false),
            ])->values()->all();
            foreach ($row->semenSires as $semenSire) {
                $sires[] = [
                    'id' => null,
                    'semen_sire_id' => (int) $semenSire->id,
                    'identification' => $semenSire->name,
                    'is_confirmed' => (bool) ($semenSire->pivot->is_confirmed ?? false),
                ];
            }

            $entity = new GestationEntity(
                id: (int) $row->id,
                startDate: $row->start_date?->format('Y-m-d'),
                estimatedDueDate: $row->estimated_due_date?->format('Y-m-d'),
                isCurrent: (bool) $row->is_current,
                success: $row->success !== null ? (bool) $row->success : null,
                lossReasonId: $row->loss_reason_id ? (int) $row->loss_reason_id : null,
                lossNotes: $row->loss_notes,
                endDate: $row->end_date?->format('Y-m-d'),
                notes: $row->notes,
                gestationStage: $row->gestation_stage instanceof GestationStage
                    ? $row->gestation_stage
                    : ($row->gestation_stage !== null ? GestationStage::tryFrom((string) $row->gestation_stage) : null),
                gestationMonths: $row->gestation_months !== null ? (float) $row->gestation_months : null,
                sires: array_map(
                    fn (array $s): SireEntry => new SireEntry($s['id'], (string) ($s['identification'] ?? ''), $s['is_confirmed'], $s['semen_sire_id']),
                    $sires
                ),
                serviceOrderId: $row->service_order_id ? (int) $row->service_order_id : null,
                calvingOverdueReportedAt: $row->calving_overdue_reported_at?->format('Y-m-d'),
                lossReasonCode: $row->lossReason?->code
            );

            $status = $this->resolveGestationStatus($row);
            $outcome = $this->resolveGestationOutcome($row);
            $notes = $row->notes;
            if ($row->loss_notes !== null && $row->loss_notes !== '') {
                $notes = $notes ? "{$notes} — {$row->loss_notes}" : $row->loss_notes;
            }

            $items[] = [
                'id' => (int) $row->id,
                'status' => $status,
                'service_start_date' => $row->start_date?->format('Y-m-d'),
                'diagnosis_date' => $row->created_at?->format('Y-m-d'),
                'estimated_calving_date' => $entity->getEstimatedDueDate(),
                'calving_date' => ! $row->is_current ? $row->end_date?->format('Y-m-d') : null,
                'outcome' => $outcome,
                'sires' => $sires,
                'notes' => $notes,
            ];
        }

        return $items;
    }

    private function resolveGestationStatus(CaravanGestation $row): string
    {
        if ($row->is_current) {
            return 'CURRENT';
        }
        if ($row->success === true) {
            return 'CALVED';
        }
        if ($row->success === false) {
            return 'LOST';
        }

        return 'SOLD';
    }

    private function resolveGestationOutcome(CaravanGestation $row): string
    {
        if ($row->is_current) {
            return 'En curso';
        }
        if ($row->success === true) {
            return 'Parto exitoso';
        }
        if ($row->lossReason !== null) {
            return (string) $row->lossReason->name;
        }
        if ($row->success === null) {
            return 'Vendida preñada';
        }

        return 'Pérdida gestacional';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readBullEvaluations(int $caravanId, int $companyId): array
    {
        return BullHealthEvaluation::withoutGlobalScopes()
            ->where('caravan_id', $caravanId)
            ->where('company_id', $companyId)
            ->orderByDesc('last_evaluation_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (BullHealthEvaluation $eval): array {
                $notesParts = array_filter([
                    $eval->observations,
                    $eval->aplomo_notes ? "Aplomos: {$eval->aplomo_notes}" : null,
                ], fn (?string $v): bool => $v !== null && trim($v) !== '');

                return [
                    'id' => (int) $eval->id,
                    'date' => $eval->last_evaluation_date?->format('Y-m-d'),
                    'result' => (string) $eval->status,
                    'scrotal_circumference' => $eval->scrotal_circumference_cm !== null
                        ? (float) $eval->scrotal_circumference_cm
                        : null,
                    'notes' => $notesParts !== [] ? implode(' | ', $notesParts) : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readBodyConditions(int $caravanId, int $companyId): array
    {
        return CaravanBodyCondition::withoutGlobalScopes()
            ->where('caravan_id', $caravanId)
            ->whereHas('caravan', fn ($q) => $q->withoutGlobalScopes()->where('company_id', $companyId))
            ->orderByDesc('assessed_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (CaravanBodyCondition $bc): array => [
                'id' => (int) $bc->id,
                'date' => $bc->assessed_at?->format('Y-m-d'),
                'score' => (float) $bc->score,
                'notes' => $bc->notes,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readDiagnoses(int $caravanId, int $companyId): array
    {
        return VeterinaryDiagnosis::withoutGlobalScopes()
            ->with(['pathogen:id,code,name,is_disqualifying', 'veterinarian:id,name'])
            ->where('caravan_id', $caravanId)
            ->where('company_id', $companyId)
            ->orderByDesc('diagnosis_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (VeterinaryDiagnosis $diag): array => [
                'id' => (int) $diag->id,
                'date' => $diag->diagnosis_date?->format('Y-m-d'),
                'diagnosis' => $diag->pathogen?->name ?? 'Diagnóstico clínico',
                'severity' => $diag->pathogen?->is_disqualifying ? 'DISQUALIFYING' : (string) $diag->status,
                'treatment' => (string) $diag->status,
                'veterinarian' => $diag->veterinarian?->name,
                'notes' => $diag->treatment_notes,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, identification: ?string, breed: ?string}|null
     */
    private function readParent(?int $parentId, int $companyId): ?array
    {
        if ($parentId === null) {
            return null;
        }

        $parent = Caravan::withoutGlobalScopes()
            ->with('breedRelation:id,name')
            ->where('company_id', $companyId)
            ->find($parentId);

        if ($parent === null) {
            return null;
        }

        return [
            'id' => (int) $parent->id,
            'identification' => $parent->identification,
            'breed' => $parent->breedRelation?->name,
        ];
    }

    /**
     * @return list<array{id: int, identification: ?string, sex: ?string, birth_date: ?string, category: ?string}>
     */
    private function readOffspring(int $caravanId, int $companyId): array
    {
        return CaravanLineage::withoutGlobalScopes()
            ->with(['caravan' => fn ($q) => $q->withoutGlobalScopes()->with('categoryRelation:id,name,code')])
            ->where(fn ($q) => $q->where('mother_id', $caravanId)->orWhere('father_id', $caravanId))
            ->whereHas('caravan', fn ($q) => $q->withoutGlobalScopes()->where('company_id', $companyId))
            ->orderByDesc('birth_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (CaravanLineage $lineage): array {
                $calf = $lineage->caravan;

                return [
                    'id' => (int) $lineage->caravan_id,
                    'identification' => $calf?->identification,
                    'sex' => $calf?->sex?->value,
                    'birth_date' => $lineage->birth_date?->format('Y-m-d'),
                    'category' => $calf?->categoryRelation?->name ?? $calf?->categoryRelation?->code,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readMovements(int $caravanId, int $companyId): array
    {
        return CaravanMovement::withoutGlobalScopes()
            ->with(['fromBatch:id,name', 'toBatch:id,name'])
            ->where('caravan_id', $caravanId)
            ->where('company_id', $companyId)
            ->orderByDesc('movement_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (CaravanMovement $m): array => [
                'id' => (int) $m->id,
                'date' => $m->movement_date?->format('Y-m-d H:i:s'),
                'type' => (string) $m->type,
                'from_batch' => $m->fromBatch?->name,
                'to_batch' => $m->toBatch?->name,
                'from_renspa' => $m->from_renspa,
                'to_renspa' => $m->renspa,
                'observations' => $m->observations,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readCategoryChanges(int $caravanId, int $companyId): array
    {
        return CaravanCategoryChange::withoutGlobalScopes()
            ->with(['fromCategory:id,name,code', 'toCategory:id,name,code'])
            ->where('caravan_id', $caravanId)
            ->where('company_id', $companyId)
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->get()
            ->map(function (CaravanCategoryChange $change): array {
                $cause = CategoryChangeCause::tryFrom((string) $change->cause);
                $source = $change->source_type !== null
                    ? CategoryChangeSource::tryFrom((string) $change->source_type)
                    : null;

                return [
                    'id' => (int) $change->id,
                    'date' => $change->occurred_on?->format('Y-m-d'),
                    'from_category' => $change->fromCategory?->name ?? $change->fromCategory?->code,
                    'to_category' => $change->toCategory?->name ?? $change->toCategory?->code,
                    'cause' => $cause?->label() ?? (string) $change->cause,
                    'source' => $source?->label() ?? ($change->source_type !== null ? (string) $change->source_type : null),
                    'notes' => $change->notes,
                ];
            })
            ->values()
            ->all();
    }
}
