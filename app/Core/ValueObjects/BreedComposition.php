<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use InvalidArgumentException;

/**
 * The breed make-up of an animal: each breed with its exact share over 65536 (2^16), so that
 * halving it generation after generation never rounds (D10). Breed key 0 is "sin detalle": the
 * part inherited from a crossbred animal of unknown make-up. The shares always add up to 65536 (I1).
 */
final class BreedComposition
{
    public const WHOLE = 65536;

    /** Key of the part of unknown breed ("sin detalle"). Breed ids start at 1. */
    public const UNKNOWN = 0;

    /** @var array<int, int> breed id (0 = unknown) => share, sorted by key, no zero shares */
    private readonly array $shares;

    /**
     * @param array<int, int> $shares
     */
    private function __construct(array $shares)
    {
        $clean = [];
        foreach ($shares as $breedId => $share) {
            if ($breedId < 0) {
                throw new InvalidArgumentException("Invalid breed id {$breedId} in a breed composition.");
            }
            if ($share < 0 || $share > self::WHOLE) {
                throw new InvalidArgumentException("Invalid share {$share} in a breed composition.");
            }
            if ($share > 0) {
                $clean[$breedId] = $share;
            }
        }
        if (array_sum($clean) !== self::WHOLE) {
            throw new InvalidArgumentException('The shares of a breed composition must add up to ' . self::WHOLE . '.');
        }
        ksort($clean);
        $this->shares = $clean;
    }

    /** 100 % of one breed: an animal bought or loaded as pure or synthetic (D2, D3). */
    public static function ofBreed(int $breedId): self
    {
        return new self([$breedId => self::WHOLE]);
    }

    /** 100 % "sin detalle": an animal bought or loaded as Cruza without its make-up. */
    public static function unknownCross(): self
    {
        return new self([self::UNKNOWN => self::WHOLE]);
    }

    /**
     * @param array<int, int> $shares breed id (0 = unknown) => share over 65536
     */
    public static function fromShares(array $shares): self
    {
        return new self($shares);
    }

    /**
     * Half of the sire's composition and half of the dam's, breed by breed (D1). From the 17th
     * generation a share may be odd: the rounding goes to the largest breed so the sum stays whole.
     */
    public static function offspringOf(self $sire, self $dam): self
    {
        $sums = [];
        foreach ([$sire->shares, $dam->shares] as $shares) {
            foreach ($shares as $breedId => $share) {
                $sums[$breedId] = ($sums[$breedId] ?? 0) + $share;
            }
        }

        $halves = array_map(static fn (int $sum): int => intdiv($sum, 2), $sums);
        $rest = self::WHOLE - array_sum($halves);
        if ($rest > 0) {
            $halves[self::largestKey($halves)] += $rest;
        }

        return new self($halves);
    }

    /** @return array<int, int> breed id (0 = unknown) => share */
    public function shares(): array
    {
        return $this->shares;
    }

    public function shareOf(int $breedId): int
    {
        return $this->shares[$breedId] ?? 0;
    }

    /**
     * The known breed with the largest share; "sin detalle" never counts (D13).
     *
     * @return array{breed_id: int, share: int}|null
     */
    public function dominant(): ?array
    {
        $known = $this->shares;
        unset($known[self::UNKNOWN]);
        if ($known === []) {
            return null;
        }
        $breedId = self::largestKey($known);

        return ['breed_id' => $breedId, 'share' => $known[$breedId]];
    }

    /** True when the whole animal is this breed. */
    public function isWholly(int $breedId): bool
    {
        return $this->shareOf($breedId) === self::WHOLE;
    }

    public function equals(self $other): bool
    {
        return $this->shares === $other->shares;
    }

    /**
     * The order to show it (D11): the largest share first; on a tie, the breed the sire carries
     * more of first; "sin detalle" always last.
     *
     * @return list<array{breed_id: int|null, share: int}>
     */
    public function ordered(?self $sire = null): array
    {
        $rows = [];
        foreach ($this->shares as $breedId => $share) {
            $rows[] = ['breed_id' => $breedId === self::UNKNOWN ? null : $breedId, 'share' => $share];
        }

        usort($rows, static function (array $a, array $b) use ($sire): int {
            if (($a['breed_id'] === null) !== ($b['breed_id'] === null)) {
                return $a['breed_id'] === null ? 1 : -1;
            }
            if ($a['share'] !== $b['share']) {
                return $b['share'] <=> $a['share'];
            }
            if ($sire !== null && $a['breed_id'] !== null && $b['breed_id'] !== null) {
                $bySire = $sire->shareOf($b['breed_id']) <=> $sire->shareOf($a['breed_id']);
                if ($bySire !== 0) {
                    return $bySire;
                }
            }

            return ($a['breed_id'] ?? 0) <=> ($b['breed_id'] ?? 0);
        });

        return $rows;
    }

    /** The share as a percentage, e.g. 49152 → 75.0. */
    public static function percent(int $share): float
    {
        return $share * 100 / self::WHOLE;
    }

    /** The share as a reduced fraction, e.g. 49152 → "3/4", 65536 → "1". */
    public static function fraction(int $share): string
    {
        if ($share === self::WHOLE) {
            return '1';
        }
        $numerator = $share;
        $denominator = self::WHOLE;
        while ($numerator % 2 === 0 && $denominator > 1) {
            $numerator = intdiv($numerator, 2);
            $denominator = intdiv($denominator, 2);
        }

        return "{$numerator}/{$denominator}";
    }

    /**
     * @param array<int, int> $shares
     */
    private static function largestKey(array $shares): int
    {
        $best = null;
        foreach ($shares as $breedId => $share) {
            // On a tie a known breed wins over "sin detalle", then the lower id: deterministic.
            if ($best === null
                || $share > $shares[$best]
                || ($share === $shares[$best] && $best === self::UNKNOWN && $breedId !== self::UNKNOWN)) {
                $best = $breedId;
            }
        }

        return (int) $best;
    }
}
