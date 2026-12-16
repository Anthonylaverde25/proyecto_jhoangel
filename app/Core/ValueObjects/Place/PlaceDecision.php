<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Place;

/**
 * The user's answer to one group of the place review, sent with the start.
 */
final readonly class PlaceDecision
{
    public function __construct(
        public string $group,
        public string $action,
        public ?int $destinationBatchId = null,
        public ?int $destinationPaddockId = null,
        public ?string $reason = null,
    ) {
    }

    /** The batch a question «{prefix}:{batch id}» is about, when this answers one. */
    public function batchIn(string $prefix): ?int
    {
        return preg_match('/^' . preg_quote($prefix, '/') . ':(\d+)$/', $this->group, $m) === 1 ? (int) $m[1] : null;
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            group: (string) ($row['group'] ?? ''),
            action: strtoupper((string) ($row['action'] ?? '')),
            destinationBatchId: isset($row['destination_batch_id']) ? (int) $row['destination_batch_id'] : null,
            destinationPaddockId: isset($row['destination_paddock_id']) ? (int) $row['destination_paddock_id'] : null,
            reason: isset($row['reason']) && trim((string) $row['reason']) !== '' ? trim((string) $row['reason']) : null,
        );
    }
}
