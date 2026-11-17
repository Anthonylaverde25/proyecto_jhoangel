<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Enums\AiWriteAction;
use App\Core\ValueObjects\AiClientOrigin;
use App\Core\ValueObjects\AiClientWriteFilter;
use App\Core\ValueObjects\AiClientWriteRow;
use App\Core\ValueObjects\AiWriteSubject;

/** The traceability of AI writes (ai_client_writes): appended, never changed. */
interface IAiClientWriteRepository
{
    /** @param list<AiWriteSubject> $subjects one row each, all under $operationId */
    public function record(string $operationId, AiClientOrigin $origin, AiWriteAction $action, array $subjects): void;

    /**
     * @return array{items: list<AiClientWriteRow>, total: int, page: int, per_page: int, channel_counts: array<string, int>}
     *         channel_counts: per channel, under every filter but the channel itself
     */
    public function paginate(AiClientWriteFilter $filter): array;
}
