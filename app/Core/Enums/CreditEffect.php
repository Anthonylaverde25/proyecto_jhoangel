<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * What a credit note line of a stocked item does to the warehouse (delivery J, H2). The paper says
 * nothing official about it, so the user declares it; the AI only suggests it from the line's words.
 */
enum CreditEffect: string
{
    /** The goods went back to the provider: they leave at the credited cost, undoing that part of the purchase (RETURN_TO_PROVIDER). */
    case RETURN = 'RETURN';
    /** Only the price changed: nothing moves, the average cost goes down (PRICE_CREDIT). */
    case PRICE = 'PRICE';

    public function label(): string
    {
        return match ($this) {
            self::RETURN => 'Devuelve mercadería',
            self::PRICE => 'Sólo precio',
        };
    }
}
