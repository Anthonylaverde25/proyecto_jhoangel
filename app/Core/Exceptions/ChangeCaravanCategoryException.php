<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * A manual category change with animals or fields to correct, keyed by position ("caravan_ids.0").
 */
final class ChangeCaravanCategoryException extends FieldValidationException
{
}
