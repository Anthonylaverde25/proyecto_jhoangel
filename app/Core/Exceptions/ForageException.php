<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/** A broken rule of the company's forage list: missing or repeated name. */
final class ForageException extends FieldValidationException
{
}
