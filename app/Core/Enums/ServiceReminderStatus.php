<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * State of a service location reminder (P27). SENT waits for the answer; the next reminder turns an
 * unanswered one into UNANSWERED. NO_RECIPIENT: the order has no responsible person reachable by
 * WhatsApp, and it counts as unanswered.
 */
enum ServiceReminderStatus: string
{
    case SENT = 'SENT';
    case CONFIRMED = 'CONFIRMED';
    case CHANGES = 'CHANGES';
    case UNANSWERED = 'UNANSWERED';
    case NO_RECIPIENT = 'NO_RECIPIENT';

    public function isAnswered(): bool
    {
        return $this === self::CONFIRMED || $this === self::CHANGES;
    }
}
