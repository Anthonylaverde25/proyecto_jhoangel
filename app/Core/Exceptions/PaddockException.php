<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * A broken rule of paddocks and batch stays: duplicated name or code, inactive paddock, a move dated
 * before the current entry, a batch that cannot occupy a paddock.
 */
final class PaddockException extends FieldValidationException
{
}
