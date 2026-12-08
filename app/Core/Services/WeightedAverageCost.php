<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\Decimal;

/**
 * Weighted average cost per (warehouse, item), logical schema 5.4. Pure: takes the balance and
 * average before a movement and gives them after it. Quantities are always positive; the caller
 * says whether the movement enters or leaves.
 */
final class WeightedAverageCost
{
    public const COST_SCALE = 6;

    /**
     * An entry at its own cost. With nothing (or less than nothing) in stock the entry sets the
     * average: dividing by zero or by a negative balance makes no sense.
     *
     * @return array{balance: Decimal, average: Decimal}
     */
    public function enter(Decimal $balance, Decimal $average, Decimal $quantity, Decimal $unitCost): array
    {
        $after = $balance->add($quantity);
        if (!$balance->isPositive() || !$after->isPositive()) {
            return ['balance' => $after, 'average' => $unitCost->round(self::COST_SCALE)];
        }

        $value = $balance->mul($average)->add($quantity->mul($unitCost));

        return ['balance' => $after, 'average' => $value->div($after)->round(self::COST_SCALE)];
    }

    /**
     * An exit at the current average, which does not change.
     *
     * @return array{balance: Decimal, average: Decimal}
     */
    public function leave(Decimal $balance, Decimal $average, Decimal $quantity): array
    {
        return ['balance' => $balance->sub($quantity), 'average' => $average];
    }

    /**
     * Undoing an entry takes it out at its original cost. Null when what remains would be worth less
     * than nothing: the only hard block of the module (plan 4.7).
     *
     * @return array{balance: Decimal, average: Decimal}|null
     */
    public function undoEntry(Decimal $balance, Decimal $average, Decimal $quantity, Decimal $unitCost): ?array
    {
        $after = $balance->sub($quantity);
        if (!$after->isPositive()) {
            return ['balance' => $after, 'average' => $average];
        }

        $value = $balance->mul($average)->sub($quantity->mul($unitCost));
        if ($value->isNegative()) {
            return null;
        }

        return ['balance' => $after, 'average' => $value->div($after)->round(self::COST_SCALE)];
    }

    /**
     * Value without units (delivery C, Q3): spread over the valued balance. Null when there is nothing
     * valued to take it; the caller keeps it as unabsorbed.
     */
    public function addValue(Decimal $valued, Decimal $average, Decimal $amount): ?Decimal
    {
        if (!$valued->isPositive()) {
            return null;
        }

        return $average->add($amount->div($valued))->round(self::COST_SCALE);
    }

    /**
     * A price credit (delivery J, H2): value without units taken from the valued balance, never below
     * nothing. Null when there is no valued value to take it from; otherwise the new average and what
     * was taken, which is less than asked when the goods already left (the caller keeps the rest as
     * unabsorbed).
     *
     * @return array{average: Decimal, taken: Decimal}|null
     */
    public function takeValue(Decimal $valued, Decimal $average, Decimal $amount): ?array
    {
        if (!$valued->isPositive()) {
            return null;
        }
        $value = $valued->mul($average);
        if (!$value->isPositive()) {
            return null;
        }

        $taken = $amount->compare($value) > 0 ? $value : $amount;

        return ['average' => $value->sub($taken)->div($valued)->round(self::COST_SCALE), 'taken' => $taken];
    }

    /**
     * Undoing addValue. With nothing valued left there is nothing to take it from and the average stays;
     * null when the rest would be worth less than nothing (the block of plan 4.7).
     */
    public function removeValue(Decimal $valued, Decimal $average, Decimal $amount): ?Decimal
    {
        if (!$valued->isPositive()) {
            return $average;
        }

        $value = $valued->mul($average)->sub($amount);
        if ($value->isNegative()) {
            return null;
        }

        return $value->div($valued)->round(self::COST_SCALE);
    }
}
