<?php

declare(strict_types=1);

namespace App\Application\DTOs\WeaningOrders;

/**
 * Calves of an open weaning order weaned as dictated to an AI client: the order by its code as
 * said, every pending calf ("todas") or only the ones named, the ones left out, and what was said
 * of each calf at the chute (weight, note and, when the order left it for the chute, its category).
 */
final readonly class ExecuteWeaningOrderByAiDTO
{
    /**
     * @param list<string> $except tags said as left out
     * @param list<array{tag: string, category: ?string, weight: ?float, notes: ?string}> $calves
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public bool $dryRun,
        public string $order,
        public string $weaningDate,
        public ?string $weaningType,
        public bool $all,
        public array $except,
        public array $calves,
        /** On an order that decides the category at the chute: the calves said nothing of keep theirs. */
        public bool $keepRest = false,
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
