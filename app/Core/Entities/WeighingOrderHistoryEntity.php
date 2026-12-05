<?php

declare(strict_types=1);

namespace App\Core\Entities;

use DateTimeInterface;

/**
 * One timeline event recorded on a weighing order (creation, status change, assignment, WhatsApp).
 */
final readonly class WeighingOrderHistoryEntity
{
    /**
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(
        public int $id,
        public ?string $fromStatus,
        public string $toStatus,
        public ?int $actionUserId,
        public ?string $actionUserName,
        public ?string $notes,
        public ?array $metadata,
        public ?DateTimeInterface $createdAt,
    ) {
    }
}
