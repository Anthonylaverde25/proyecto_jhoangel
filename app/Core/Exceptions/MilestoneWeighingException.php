<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use DomainException;

/** A milestone weighing that cannot be recorded as asked; `errorCode` tells the screen why. */
final class MilestoneWeighingException extends DomainException
{
    public function __construct(string $message, public readonly string $errorCode)
    {
        parent::__construct($message);
    }
}
