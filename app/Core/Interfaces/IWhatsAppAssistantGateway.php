<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Exceptions\AssistantUnavailableException;

/** One WhatsApp turn of the assistant (ai-agent POST /api/v1/assistant/whatsapp-turn). */
interface IWhatsAppAssistantGateway
{
    /**
     * @param list<array{role: string, content: string}> $messages history plus the current message
     * @param array<string, mixed>|null $confirmedAction the write(s) the user confirmed: run as stored
     * @return array{text: string, confirmation: ?string, pending_action: ?array<string, mixed>, choice: ?array{question: string, options: list<string>}, tools_used: list<string>, grounded: bool}
     *         choice: a question to send with one reply button per option (only without a confirmation)
     *
     * @throws AssistantUnavailableException
     */
    public function turn(
        string $token,
        string $tenantHost,
        int $companyId,
        string $companyName,
        array $messages,
        string $appBaseUrl,
        ?array $confirmedAction = null
    ): array;
}
