<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * One record an AI write touched, as a person finds it (a caravan, an item document, a service order,
 * an entry order, a task), with a one-line summary of what was recorded on it and the details behind that line.
 */
final readonly class AiWriteSubject
{
    public const CARAVAN = 'caravan';
    public const ITEM_DOCUMENT = 'item_document';
    public const SERVICE_ORDER = 'service_order';
    public const ENTRY_ORDER = 'entry_order';
    public const TASK = 'task';
    public const BATCH = 'batch';

    /** @param array<string, mixed> $details */
    public function __construct(
        public string $type,
        public int $id,
        public string $label,
        public string $summary,
        public array $details = [],
    ) {
    }
}
