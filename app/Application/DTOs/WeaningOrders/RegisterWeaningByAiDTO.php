<?php

declare(strict_types=1);

namespace App\Application\DTOs\WeaningOrders;

/**
 * A weaning dictated to an AI client: the calves by their tag as said, where each went (batches the
 * client already resolved, a new weaning batch or "quedan en su lote") and, only when the user said
 * it, the category each takes, its weight and a note.
 */
final readonly class RegisterWeaningByAiDTO
{
    /**
     * @param list<array{key: string, target_batch_id: ?int, new_batch_name: ?string, is_confined: ?bool, stays_in_place: bool}> $destinations
     * @param list<array{tag: string, destination_key: ?string, category: ?string, weight: ?float, notes: ?string}> $calves
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public bool $dryRun,
        public string $weaningDate,
        public ?string $weaningType,
        public array $destinations,
        public array $calves,
        /** The user said the calves told without a weight were not weighed. */
        public bool $notWeighedRest = false,
        /**
         * A problem with the weighing the user told (a broken scale...).
         *
         * @var array{type: string, detail: ?string}|null
         */
        public ?array $weighingIncident = null,
    ) {
    }
}
