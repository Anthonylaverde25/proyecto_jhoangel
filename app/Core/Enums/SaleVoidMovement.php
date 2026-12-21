<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * The movement that brings an animal back when its sale is voided. It undoes a SALE on the same
 * day, so whatever reacted to the sale (service exposures, pregnancies, nursing, paddock stays) is
 * restored by the void itself and must not react to this movement as if she joined a batch anew.
 */
final class SaleVoidMovement
{
    public const TYPE = 'SALE_VOID';

    public static function is(string $movementType): bool
    {
        return strtoupper($movementType) === self::TYPE;
    }
}
