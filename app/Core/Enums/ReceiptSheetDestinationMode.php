<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Where the animals of an ING-03 go, frozen when the sheet is issued so the scan reads the paper as
 * it was printed: by the order's rules (one batch, by category, breed or sex, or transit), or — when
 * the sheet identifies head already received by count — the batches those head are already in.
 * BY_ANIMAL (each line writes its lot, chosen before printing) comes with the lot column of a
 * normal reception.
 */
enum ReceiptSheetDestinationMode: string
{
    case RULE = 'RULE';
    case BY_ANIMAL = 'BY_ANIMAL';
    case IDENTIFY = 'IDENTIFY';

    public function label(): string
    {
        return match ($this) {
            self::RULE => 'Según la orden',
            self::BY_ANIMAL => 'Lote por animal',
            self::IDENTIFY => 'Identificación de cabezas ya ingresadas',
        };
    }
}
