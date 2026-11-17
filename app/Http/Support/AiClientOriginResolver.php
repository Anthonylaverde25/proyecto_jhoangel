<?php

declare(strict_types=1);

namespace App\Http\Support;

use App\Core\Entities\McpConnectionEntity;
use App\Core\Enums\AiChannel;
use App\Core\Interfaces\ICompanyContext;
use App\Core\ValueObjects\AiClientOrigin;
use App\Http\Middleware\RestrictMcpTokenScope;
use Illuminate\Http\Request;

/**
 * The channel of an AI write, read from the request's token, never from anything the client sends:
 * - an AI client token carries its connection (set by RestrictMcpTokenScope): `whatsapp` is WhatsApp,
 *   `manual` / `oauth` is an external client over MCP;
 * - a session token on an AI route (`ai-*`, `tasks/ai`) is the in-app assistant, the only caller of
 *   those routes with the member's own session.
 */
final class AiClientOriginResolver
{
    public function __construct(
        private readonly ICompanyContext $companyContext,
    ) {
    }

    public function resolve(Request $request): AiClientOrigin
    {
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;
        $connection = $request->attributes->get(RestrictMcpTokenScope::CONNECTION_ATTRIBUTE);

        if ($connection instanceof McpConnectionEntity) {
            return new AiClientOrigin(
                channel: $connection->getSource() === McpConnectionEntity::SOURCE_WHATSAPP ? AiChannel::WHATSAPP : AiChannel::MCP,
                companyId: $connection->getCompanyId(),
                userId: $userId ?? $connection->getUserId(),
                connectionId: $connection->getId(),
            );
        }

        return new AiClientOrigin(
            channel: AiChannel::ASSISTANT,
            companyId: (int) $this->companyContext->getCompanyId(),
            userId: $userId,
        );
    }
}
