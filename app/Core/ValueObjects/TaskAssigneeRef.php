<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/** The employee a task is scheduled for, with the name to show. */
final class TaskAssigneeRef
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
    ) {
    }
}
