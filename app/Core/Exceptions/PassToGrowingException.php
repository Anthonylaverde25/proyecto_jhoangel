<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/** «Pasar a Recría» refused: the message goes under the field that has to change. */
final class PassToGrowingException extends FieldValidationException
{
}
