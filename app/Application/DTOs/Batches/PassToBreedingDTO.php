<?php

declare(strict_types=1);

namespace App\Application\DTOs\Batches;

use App\Core\Enums\BreedingStepAnswer;

/** What the user answered about the pregnant females of a Recría batch. */
final readonly class PassToBreedingDTO
{
    /**
     * @param list<int>|null $caravanIds the ones that pass; null = all of them
     * @param BreedingStepAnswer|null $rest what happens with the ones that do not pass
     * @param bool|null $toReplacement whether the ones that are not replacement heifers become so
     */
    public function __construct(
        public int $batchId,
        public ?BreedingStepAnswer $answer,
        public ?int $targetBatchId = null,
        public ?string $newBatchName = null,
        public ?array $caravanIds = null,
        public ?BreedingStepAnswer $rest = null,
        public ?bool $toReplacement = null,
    ) {
    }

    /** @param array<string, mixed> $row validated */
    public static function fromArray(array $row, ?int $batchId = null): self
    {
        $name = trim((string) ($row['new_batch_name'] ?? ''));

        return new self(
            batchId: $batchId ?? (int) $row['batch_id'],
            answer: BreedingStepAnswer::tryFrom((string) ($row['answer'] ?? '')),
            targetBatchId: isset($row['target_batch_id']) ? (int) $row['target_batch_id'] : null,
            newBatchName: $name !== '' ? $name : null,
            caravanIds: isset($row['caravan_ids']) ? array_values(array_unique(array_map('intval', (array) $row['caravan_ids']))) : null,
            rest: BreedingStepAnswer::tryFrom((string) ($row['rest'] ?? '')),
            toReplacement: isset($row['to_replacement']) ? (bool) $row['to_replacement'] : null,
        );
    }
}
