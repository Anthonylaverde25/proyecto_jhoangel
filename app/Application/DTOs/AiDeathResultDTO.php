<?php

declare(strict_types=1);

namespace App\Application\DTOs;

/** What an AI client recorded when it registered a death, to repeat back to the user. */
final readonly class AiDeathResultDTO
{
    public function __construct(
        public int $caravanId,
        public string $identification,
        public string $deathDate,
        public string $causeName,
        public ?string $fromBatchName,
        public ?string $deathBatchName,
        public ?string $observations,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'caravan_id' => $this->caravanId,
            'identification' => $this->identification,
            'death_date' => $this->deathDate,
            'cause_name' => $this->causeName,
            'from_batch_name' => $this->fromBatchName,
            'death_batch_name' => $this->deathBatchName,
            'observations' => $this->observations,
        ];
    }
}
