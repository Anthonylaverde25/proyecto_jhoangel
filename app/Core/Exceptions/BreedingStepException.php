<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * A step of pregnant females from Recría to Cría that cannot be recorded or undone as it was asked.
 * What the user has to answer goes under breeding_steps.{batch id}.{field}.
 */
final class BreedingStepException extends FieldValidationException
{
    public static function inBatch(int $batchId, string $field, string $message): self
    {
        return self::on("breeding_steps.{$batchId}.{$field}", $message);
    }
}
