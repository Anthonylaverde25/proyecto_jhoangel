<?php

declare(strict_types=1);

namespace App\Application\DTOs\Caravans;

/**
 * Tags dictated to an AI client for calves born without one ("la cría de la 1007 es la 2045"):
 * each calf told by its mother's tag as said, and its sex only when the mother has more than one.
 */
final readonly class TagCalvesByAiDTO
{
    /**
     * @param list<array{mother: string, tag: string, sex: ?string}> $items
     */
    public function __construct(
        public int $companyId,
        public string $taggedAt,
        public bool $dryRun,
        public array $items
    ) {
    }
}
