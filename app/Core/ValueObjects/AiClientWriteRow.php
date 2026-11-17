<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\AiChannel;
use App\Core\Enums\AiWriteAction;

/** One recorded AI write, as Configuración → Registros de IA lists it. */
final readonly class AiClientWriteRow
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public int $id,
        public string $operationId,
        public AiChannel $channel,
        public AiWriteAction $action,
        public string $subjectType,
        public int $subjectId,
        public string $subjectLabel,
        public string $summary,
        public array $details,
        public ?int $userId,
        public ?string $userName,
        public ?int $connectionId,
        public ?string $connectionName,
        public string $createdAt,
    ) {
    }
}
