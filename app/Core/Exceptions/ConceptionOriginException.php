<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * Females whose months point to days before the service and nobody said when they got pregnant:
 * keyed by conception_origins.{question key}.
 */
final class ConceptionOriginException extends FieldValidationException
{
}
