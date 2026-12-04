<?php

declare(strict_types=1);

namespace App\Application\DTOs\BirthOrders;

/**
 * Calvings dictated to an AI client ("la 1007 parió una hembra de 32 kilos"), by the mother's tag
 * as the user said it. `dryRun` checks everything the registration would do and writes nothing.
 */
final readonly class RegisterBirthsByAiDTO
{
    /**
     * @param list<array{tag: string, outcome: string, calf_sex: ?string, calf_weight: ?float, calf_breed: ?string, calf_color: ?string, calf_tag: ?string, father: ?string, birth_date: ?string, observations: ?string}> $births
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public string $roundDate,
        public bool $dryRun,
        public array $births,
        /** The user said the live calves told without a weight are weighed later. */
        public bool $notWeighedRest = false,
        /**
         * A problem with the weighing the user told (a broken scale...).
         *
         * @var array{type: string, detail: ?string}|null
         */
        public ?array $weighingIncident = null
    ) {
    }
}
