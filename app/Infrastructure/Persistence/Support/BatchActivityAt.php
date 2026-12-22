<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Support;

use App\Core\Enums\BreedingStepKind;
use App\Models\Batch;
use App\Models\BreedingStep;

/**
 * The activity a batch had the day something happened in it. A batch changes activity only when the
 * whole of it steps from Recría to Cría (BreedingStepKind::WHOLE_BATCH): what happened before that
 * step counts in the activity it had then. An undone step never happened.
 *
 * The same day, a movement is before the step when it was already recorded (last_movement_id, P6);
 * anything else, when it was created before the step.
 *
 * It is the only place with this rule: as SQL for the reports, so their filters are solved in the
 * database, and over a loaded batch for a document.
 */
final class BatchActivityAt
{
    /**
     * SQL of the activity id. The arguments are column expressions of the query it is used in, never
     * user input.
     *
     * @param string $batch alias of the batches table; it may be null (left join)
     * @param string $day date of the fact
     * @param string|null $movementId id of the movement, when the fact is one
     * @param string|null $createdAt when the fact was recorded, when it is not a movement
     */
    public static function sql(string $batch, string $day, ?string $movementId = null, ?string $createdAt = null): string
    {
        $sameDay = $movementId !== null ? "bs.last_movement_id >= {$movementId}" : "bs.created_at >= {$createdAt}";
        $kind = BreedingStepKind::WHOLE_BATCH->value;

        return "COALESCE((SELECT bs.from_activity_id FROM breeding_steps bs WHERE bs.source_batch_id = {$batch}.id"
            . " AND bs.kind = '{$kind}' AND bs.voided_at IS NULL"
            . " AND (DATE(bs.stepped_on) > DATE({$day}) OR (DATE(bs.stepped_on) = DATE({$day}) AND {$sameDay}))"
            . " ORDER BY bs.stepped_on, bs.id LIMIT 1), {$batch}.activity_id)";
    }

    /** Name of the activity for a document of that day (Batch::wholeBatchSteps and activity loaded). */
    public static function name(Batch $batch, string $day, ?\DateTimeInterface $createdAt): ?string
    {
        $step = $batch->wholeBatchSteps->first(static function (BreedingStep $step) use ($day, $createdAt): bool {
            $steppedOn = $step->stepped_on->format('Y-m-d');

            return $steppedOn > $day || ($steppedOn === $day && $createdAt !== null && $step->created_at >= $createdAt);
        });

        return $step !== null ? $step->fromActivity?->name : $batch->activity?->name;
    }
}
