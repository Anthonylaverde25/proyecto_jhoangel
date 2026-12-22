<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * The movement that brings an animal back when the transfer that moved her is undone. It cancels a
 * TRANSFER on the same day: what reacted to that one is restored by whoever undoes it, and she does
 * not go through the door of a batch she never should have left.
 */
final class TransferVoidMovement
{
    public const TYPE = 'TRANSFER_VOID';

    public static function is(string $movementType): bool
    {
        return strtoupper($movementType) === self::TYPE;
    }
}
