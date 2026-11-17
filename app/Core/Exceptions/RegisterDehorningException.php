<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * A dehorning registration batch with items to correct, keyed by position ("items.0.caravan_id", etc.).
 */
final class RegisterDehorningException extends FieldValidationException
{
}
