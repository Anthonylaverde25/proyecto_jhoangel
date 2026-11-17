<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\AiChannel;

/** Who asked an AI channel to write, and through which door. Resolved by the API from the request's token. */
final readonly class AiClientOrigin
{
    public function __construct(
        public AiChannel $channel,
        public int $companyId,
        public ?int $userId,
        /** The MCP or WhatsApp connection behind the token; null for the in-app assistant. */
        public ?int $connectionId = null,
    ) {
    }
}
