<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * The place of a service is not settled yet: per group of the place review (place_decisions.{key}),
 * what still stops the start or waits for the user's choice.
 */
final class ServicePlaceException extends FieldValidationException
{
}
