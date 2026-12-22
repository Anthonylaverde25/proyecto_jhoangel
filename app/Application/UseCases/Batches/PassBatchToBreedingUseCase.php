<?php

declare(strict_types=1);

namespace App\Application\UseCases\Batches;

use App\Application\DTOs\Batches\PassToBreedingDTO;
use App\Application\Services\BreedingStepReview;
use App\Core\Enums\BreedingStepAnswer;
use App\Core\Exceptions\BreedingStepException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\Services\BreedingStepPolicy;

/**
 * «Pasar a Cría» from the batch, outside a closing: the same answers, with the day it happened.
 */
final class PassBatchToBreedingUseCase
{
    public function __construct(
        private readonly BreedingStepReview $review,
        private readonly BreedingStepPolicy $policy,
        private readonly IBreedingStepRepository $steps,
        private readonly IBatchRepository $batches,
        private readonly PassToBreedingUseCase $pass,
    ) {
    }

    /**
     * @return array<string, mixed> see PassToBreedingUseCase
     *
     * @throws BreedingStepException
     */
    public function __invoke(PassToBreedingDTO $dto, string $date, string $today, int $companyId, ?int $userId): array
    {
        if ($this->batches->findById($dto->batchId) === null) {
            throw BreedingStepException::inBatch($dto->batchId, 'answer', 'Ese lote no existe.');
        }
        $batch = $this->review->batch($dto->batchId, $companyId);
        $calved = $this->steps->calvedIn([$batch->id], $companyId);
        if ($date > $today) {
            throw BreedingStepException::inBatch($batch->id, 'date', 'La fecha no puede ser futura.');
        }

        if ($dto->answer?->kind() !== null) {
            $passing = [];
            foreach ($this->policy->candidates($batch, $calved) as $animal) {
                if ($dto->answer === BreedingStepAnswer::WHOLE_BATCH || $dto->caravanIds === null || in_array($animal->id, $dto->caravanIds, true)) {
                    $passing[$animal->id] = $animal->tag;
                }
            }
            $this->assertNotBefore($batch->id, $passing, $date, $companyId);
        }

        return ($this->pass)($dto, $batch, $date, $companyId, $userId, null, $calved);
    }

    /** @param array<int, string> $passing tag by id */
    private function assertNotBefore(int $batchId, array $passing, string $date, int $companyId): void
    {
        foreach ($this->steps->factsBeforePassing(array_keys($passing), $companyId) as $id => $facts) {
            foreach ($facts as $fact => $day) {
                if ($day > $date) {
                    $on = (new \DateTimeImmutable($day))->format('d/m/Y');
                    $said = match ($fact) {
                        'entered' => "entró al lote el {$on}",
                        'diagnosed' => "tuvo su tacto el {$on}",
                        default => "parió el {$on}",
                    };
                    throw BreedingStepException::inBatch($batchId, 'date', "{$passing[$id]} {$said}: el paso no puede ser anterior.");
                }
            }
        }
    }
}
