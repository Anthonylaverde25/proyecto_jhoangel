<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Lifecycle status of a task: pending (open) or completed (done).
 */
enum TaskStatus: string
{
    case PENDING = 'pending';
    case COMPLETED = 'completed';

    public static function default(): self
    {
        return self::PENDING;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::cases());
    }
}
