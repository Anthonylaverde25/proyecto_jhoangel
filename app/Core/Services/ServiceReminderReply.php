<?php

declare(strict_types=1);

namespace App\Core\Services;

/**
 * The buttons of a service location reminder (P27): «Sí» and «Hubo cambios». Their id carries the
 * reminder, so the answer finds it whatever else the conversation is doing.
 */
final class ServiceReminderReply
{
    public const YES = 'yes';
    public const CHANGES = 'changes';
    private const PREFIX = 'service_reminder';

    public static function payload(int $reminderId, string $answer): string
    {
        return self::PREFIX . ":{$reminderId}:{$answer}";
    }

    /** @return array{reminder_id: int, answer: string}|null */
    public static function parse(?string $choiceId): ?array
    {
        if ($choiceId === null || preg_match('/^' . self::PREFIX . ':(\d+):(' . self::YES . '|' . self::CHANGES . ')$/', $choiceId, $m) !== 1) {
            return null;
        }

        return ['reminder_id' => (int) $m[1], 'answer' => $m[2]];
    }
}
