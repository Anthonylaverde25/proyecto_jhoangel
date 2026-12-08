<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\Decimal;

/**
 * Which part of a purchase is still in the warehouse (delivery J, H2 v2), under the weighted average:
 * the warehouse does not know which supplier each unit came from, so every exit takes the same share
 * of everything there was. A later purchase mixes in but never brings back what already left.
 *
 * Two suppliers deliver 200 kg each, 300 of the 400 kg are used: a quarter of each purchase remains,
 * 50 kg of each. A price credit on one of them lowers the stock by that quarter and the rest belongs
 * to what already left (consumed, returned or moved to another warehouse).
 */
final class PurchaseRemainingShare
{
    /**
     * Share (0..1) of one entry still in stock after the exits that came later.
     *
     * @param list<array{quantity: Decimal, balance_after: Decimal}> $exits in the order they happened
     */
    public function ofEntry(array $exits): Decimal
    {
        $share = Decimal::of(1);
        foreach ($exits as $exit) {
            $before = $exit['balance_after']->add($exit['quantity']);
            if (!$before->isPositive() || !$exit['balance_after']->isPositive()) {
                return Decimal::zero();
            }
            $share = $share->mul($exit['balance_after']->div($before));
        }

        return $share;
    }

    /**
     * Share of several entries of the same item (one or more credited invoices), weighted by the
     * quantity each one brought. Null when none of them carries a quantity.
     *
     * @param list<array{quantity: Decimal, share: Decimal}> $entries
     */
    public function ofEntries(array $entries): ?Decimal
    {
        $total = Decimal::zero();
        $remaining = Decimal::zero();
        foreach ($entries as $entry) {
            if (!$entry['quantity']->isPositive()) {
                continue;
            }
            $total = $total->add($entry['quantity']);
            $remaining = $remaining->add($entry['quantity']->mul($entry['share']));
        }

        return $total->isPositive() ? $remaining->div($total) : null;
    }
}
