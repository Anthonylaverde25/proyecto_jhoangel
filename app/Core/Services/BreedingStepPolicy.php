<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\BatchEntity;
use App\Core\Enums\BreedingStepAnswer;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;

/**
 * Which batches are asked how their pregnant females become Cría, and what can be answered. The
 * user always decides: a suggested answer is only marked as such, never chosen.
 */
final class BreedingStepPolicy
{
    private const GROWING = 'RECRIA';
    private const CALF = 'TERNERO';

    /**
     * The females the question is about: the pregnant ones and the ones that calved before it was
     * answered.
     *
     * @param list<int> $calvedIds females with a calf at foot
     * @return list<PlaceAnimal>
     */
    public function candidates(PlaceBatch $batch, array $calvedIds = []): array
    {
        // Only own batches of Recría: the females of Cría are there already, and the ones of
        // Invernada are not asked about.
        if (!$batch->breedingBatch || strtoupper((string) $batch->activityCode) !== self::GROWING) {
            return [];
        }

        return array_values(array_filter(
            $batch->animals,
            static fn (PlaceAnimal $a): bool => $a->female && ($a->pregnant || in_array($a->id, $calvedIds, true))
        ));
    }

    /** Why the whole batch cannot become Cría, or null when it can. */
    public function wholeBatchProblem(PlaceBatch $batch): ?string
    {
        $males = 0;
        $calves = 0;
        foreach ($this->standing($batch) as $animal) {
            if (!$animal->female) {
                $males++;
            } elseif ($animal->categoryCode === self::CALF) {
                $calves++;
            }
        }

        return match (true) {
            $males > 0 => $males === 1 ? 'Hay un macho en el lote.' : "Hay {$males} machos en el lote.",
            $calves > 0 => $calves === 1 ? 'Hay una ternera en el lote.' : "Hay {$calves} terneras en el lote.",
            default => null,
        };
    }

    /**
     * The whole batch, only when it can pass and every female in it is one of the candidates.
     *
     * @param list<int> $calvedIds
     */
    public function suggested(PlaceBatch $batch, array $calvedIds = []): ?BreedingStepAnswer
    {
        $candidates = $this->candidates($batch, $calvedIds);

        return $candidates !== []
            && $this->wholeBatchProblem($batch) === null
            && count($candidates) === count($this->standing($batch))
                ? BreedingStepAnswer::WHOLE_BATCH
                : null;
    }

    /** Whether the batch can be offered as the Cría batch they go to. */
    public function canReceive(BatchEntity $target, int $sourceBatchId): bool
    {
        return $target->getId() !== $sourceBatchId
            && $target->isOwn()
            && $target->isActive()
            && !$target->isSystem()
            && $target->isCria();
    }

    /**
     * The batch without the calves at foot, that go where their mothers go.
     *
     * @return list<PlaceAnimal>
     */
    private function standing(PlaceBatch $batch): array
    {
        return array_values(array_filter($batch->animals, static fn (PlaceAnimal $a): bool => $a->nursing !== true));
    }
}
