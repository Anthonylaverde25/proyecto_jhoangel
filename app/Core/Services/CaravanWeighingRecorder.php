<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\CaravanWeightEntity;
use App\Core\Exceptions\AnimalDeathException;
use App\Core\Interfaces\ICaravanDeathRepository;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Interfaces\ICaravanWeightRepository;
use App\Core\Interfaces\IMilestoneWeighingRepository;
use App\Core\ValueObjects\MilestoneWeighingWindow;
use App\Core\ValueObjects\WeighingReading;

/**
 * The only way a weight reaches the history of an animal.
 *
 * It owns the rule of the current weight: a reading is current only if no other weighing of the
 * animal is dated after it. A weighing loaded late (a sheet scanned a week after, a registered
 * order) joins the history without displacing a newer one, so the batch is never recomputed over
 * an older number.
 *
 * It also closes the calf's pending birth or weaning weight: a weighing of the animal itself
 * taken within the company's scale is that milestone weight, recorded with its type, and the days
 * elapsed and the stage are kept. Past the scale it stays what it was (a control).
 *
 * It does not recompute batches: the caller knows whether the event measured the same set or
 * changed it, and recomputes once per batch with that cause.
 */
final class CaravanWeighingRecorder
{
    public function __construct(
        private readonly ICaravanWeightRepository $weights,
        private readonly ICaravanDeathRepository $deaths,
        private readonly IMilestoneWeighingRepository $milestones,
    ) {
    }

    /**
     * @throws AnimalDeathException a weighing dated after the animal died
     */
    public function record(int $caravanId, WeighingReading $reading): CaravanWeightEntity
    {
        // A weighing loaded late, dated before the death, still belongs to its history.
        $diedOn = $this->deaths->deathDates([$caravanId])[$caravanId] ?? null;
        if ($diedOn !== null && $reading->date->format('Y-m-d') > $diedOn) {
            throw AnimalDeathException::weighedAfterDeath($diedOn);
        }

        $date = $reading->date->format('Y-m-d');
        $milestone = $this->pendingMilestoneFor($caravanId, $reading);
        if ($milestone !== null) {
            $reading = $this->asMilestoneWeight($reading, $milestone['milestone']->weighingType());
        }

        $isCurrent = !$this->weights->hasWeighingAfter($caravanId, $reading->date);

        if ($isCurrent) {
            $this->weights->markAllNonCurrentForCaravan($caravanId);
        }

        $saved = $this->weights->save(new CaravanWeightEntity(
            id: null,
            caravanId: $caravanId,
            weight: $reading->weight,
            current: $isCurrent,
            weighingDate: $reading->date,
            notes: $reading->notes,
            type: $reading->type,
            method: $reading->method,
            shrunkCondition: $reading->shrunkCondition,
            shrinkPct: $reading->shrinkPct,
            weighingTime: $reading->time,
            source: $reading->source,
            weighingOrderId: $reading->weighingOrderId,
        ));

        if ($milestone !== null && $saved->getId() !== null) {
            $this->milestones->markWeighed($milestone['id'], (int) $saved->getId(), $date, $milestone['elapsed_days'], $milestone['stage']);
            if ($milestone['incident_id'] !== null) {
                $this->milestones->settleIncident($milestone['incident_id']);
            }
        }

        return $saved;
    }

    /**
     * The calf's pending milestone this reading can close: a weighing of the animal itself, not
     * an entry or exit weight, dated within the scale. Public so a caller can tell the user what the
     * weight it is about to record will count as.
     *
     * @return array{id: int, milestone: \App\Core\Enums\WeighingMilestone, elapsed_days: int, stage: \App\Core\Enums\MilestoneWeighingStage, incident_id: ?int}|null
     */
    public function pendingMilestoneFor(int $caravanId, WeighingReading $reading): ?array
    {
        if (!$reading->method->measuresTheAnimal() || in_array($reading->type, [WeighingTypeCode::ENTRY, WeighingTypeCode::EXIT], true)) {
            return null;
        }

        $date = $reading->date->format('Y-m-d');
        $pending = $this->milestones->findPending($caravanId, $date);
        if ($pending === null) {
            return null;
        }

        $elapsed = MilestoneWeighingWindow::daysBetween($pending['event_date'], $date);
        $stage = $this->milestones->window($pending['company_id'], $pending['milestone'])->stageFor($elapsed);

        // Too late: the milestone weight is lost and this reading stays a control.
        if (!$stage->countsAsMilestone()) {
            return null;
        }

        return [
            'id' => $pending['id'],
            'milestone' => $pending['milestone'],
            'elapsed_days' => $elapsed,
            'stage' => $stage,
            'incident_id' => $pending['incident_id'],
        ];
    }

    /** A control weighing within the scale is the milestone weight: it takes that type. */
    private function asMilestoneWeight(WeighingReading $reading, WeighingTypeCode $type): WeighingReading
    {
        if (!in_array($reading->type, [WeighingTypeCode::CONTROL, WeighingTypeCode::BATCH_CONTROL], true)) {
            return $reading;
        }

        return new WeighingReading(
            weight: $reading->weight,
            date: $reading->date,
            type: $type,
            method: $reading->method,
            source: $reading->source,
            shrunkCondition: $reading->shrunkCondition,
            shrinkPct: $reading->shrinkPct,
            time: $reading->time,
            notes: $reading->notes,
            weighingOrderId: $reading->weighingOrderId,
        );
    }
}
