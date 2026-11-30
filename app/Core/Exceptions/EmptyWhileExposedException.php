<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * An empty verdict for a female still with the bulls that is not leaving the service batch: she
 * may still get pregnant, so the verdict would mean nothing. It is recorded only when she leaves.
 */
final class EmptyWhileExposedException extends DomainException
{
    public static function for(string $identification): self
    {
        return new self(
            "{$identification}: con los toros en el lote una vacía se registra sólo si sale del lote (todavía puede "
            . 'quedar preñada). Elegí a qué lote sale, o dejala sin tactar.'
        );
    }
}
