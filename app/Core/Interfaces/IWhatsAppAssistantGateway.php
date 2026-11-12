<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Exceptions\AssistantUnavailableException;

/** One WhatsApp turn of the assistant (ai-agent POST /api/v1/assistant/whatsapp-turn). */
interface IWhatsAppAssistantGateway
{
    /**
     * @param list<array{role: string, content: string}> $messages history plus the current message
     * @return array{text: string, confirmation: ?string, tools_used: list<string>, grounded: bool}
     *
     * @throws AssistantUnavailableException
     */
    public function turn(
        string $token,
        string $tenantHost,
        int $companyId,
        string $companyName,
        array $messages,
        string $appBaseUrl
    ): array;
}
