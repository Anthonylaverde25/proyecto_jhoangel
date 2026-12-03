<?php

declare(strict_types=1);

namespace App\Application\DTOs\Caravans;

/**
 * Abortions dictated to an AI client, by the female's tag as said. "Pasa a vaca" is the user's
 * decision for a vaquillona and nobody else's: null means not said.
 */
final readonly class RegisterAbortionsByAiDTO
{
    /**
     * @param list<array{tag: string, aborted_on: ?string, becomes_cow: ?bool, notes: ?string, gestation_months: ?float}> $abortions
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public string $abortedOn,
        public bool $dryRun,
        public array $abortions
    ) {
    }
}
