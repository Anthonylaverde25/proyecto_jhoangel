<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * The door an AI write came through. The three share one catalogue of writes; the channel is only
 * recorded (traceability), it never narrows what may be written.
 */
enum AiChannel: string
{
    /** The in-app assistant (drawer), on the member's session token. */
    case ASSISTANT = 'assistant';
    /** An external AI client (Claude, Gemini) on a connection made from Configuración → Conexiones de IA. */
    case MCP = 'mcp';
    case WHATSAPP = 'whatsapp';

    public function label(): string
    {
        return match ($this) {
            self::ASSISTANT => 'Asistente de la app',
            self::MCP => 'Cliente de IA (MCP)',
            self::WHATSAPP => 'WhatsApp',
        };
    }
}
