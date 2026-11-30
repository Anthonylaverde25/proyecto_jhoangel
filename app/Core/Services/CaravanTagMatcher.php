<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\ValueObjects\CaravanTagMatch;

/**
 * Finds the caravan a person said among a known set ("1034" for RX-1034), the way an operator
 * dictates at the chute: often the number alone, without the prefix.
 *
 * - Exact: the same tag once spaces, dashes and case are ignored.
 * - Number: only digits were said and exactly one candidate ends with that number. It is a
 *   suggestion: the person confirms it before anything is recorded.
 * - Ambiguous: several candidates end with that number, or start with the digits said ("105"
 *   for RX-1050…RX-1054). The person says which one.
 * - None: nothing fits; the closest tags (one digit off or swapped) are offered as a hint.
 *
 * Never picks among several candidates and never guesses a tag that does not exist.
 */
final class CaravanTagMatcher
{
    private const MAX_OPTIONS = 5;

    /**
     * @template T of array{identification: string}
     * @param list<T> $candidates
     * @return CaravanTagMatch<T>
     */
    public static function match(string $said, array $candidates): CaravanTagMatch
    {
        $wanted = self::normalize($said);
        if ($wanted === '') {
            return CaravanTagMatch::none([]);
        }

        $exact = array_values(array_filter($candidates, static fn (array $c): bool => self::normalize($c['identification']) === $wanted));
        if (count($exact) === 1) {
            return CaravanTagMatch::exact($exact[0]);
        }
        if (count($exact) > 1) {
            return CaravanTagMatch::ambiguous(array_slice($exact, 0, self::MAX_OPTIONS), count($exact));
        }

        $digits = ctype_digit($wanted) ? self::stripZeros($wanted) : null;
        if ($digits !== null) {
            $byNumber = array_values(array_filter($candidates, static fn (array $c): bool => self::number($c['identification']) === $digits));
            if (count($byNumber) === 1) {
                return CaravanTagMatch::byNumber($byNumber[0]);
            }
            if (count($byNumber) > 1) {
                return CaravanTagMatch::ambiguous(array_slice($byNumber, 0, self::MAX_OPTIONS), count($byNumber));
            }

            // Part of the number: the person said fewer digits than the tag has.
            if (strlen($digits) >= 2) {
                $partial = array_values(array_filter($candidates, static function (array $c) use ($digits): bool {
                    $number = self::number($c['identification']);

                    return $number !== null && strlen($number) > strlen($digits) && str_starts_with($number, $digits);
                }));
                if ($partial !== []) {
                    return CaravanTagMatch::ambiguous(array_slice($partial, 0, self::MAX_OPTIONS), count($partial));
                }
            }
        }

        return CaravanTagMatch::none(self::similar($wanted, $digits, $candidates));
    }

    /** Upper case, letters and digits only: "rx-1034 " and "RX1034" are the same tag. */
    public static function normalize(string $tag): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim($tag)));
    }

    /** The trailing number of a tag without leading zeros ("RX-01034" → "1034"); null when it has none. */
    private static function number(string $tag): ?string
    {
        return preg_match('/(\d+)$/', self::normalize($tag), $m) === 1 ? self::stripZeros($m[1]) : null;
    }

    private static function stripZeros(string $digits): string
    {
        $stripped = ltrim($digits, '0');

        return $stripped === '' ? '0' : $stripped;
    }

    /**
     * Tags one keystroke away from what was said: a digit off or two digits swapped.
     *
     * @template T of array{identification: string}
     * @param list<T> $candidates
     * @return list<T>
     */
    private static function similar(string $wanted, ?string $digits, array $candidates): array
    {
        $similar = array_values(array_filter($candidates, static function (array $c) use ($wanted, $digits): bool {
            $other = $digits !== null ? self::number($c['identification']) : self::normalize($c['identification']);
            $mine = $digits ?? $wanted;

            return $other !== null && $other !== $mine && strlen($other) === strlen($mine) && self::oneKeystroke($mine, $other);
        }));

        return array_slice($similar, 0, self::MAX_OPTIONS);
    }

    /** Same length; one character differs, or two adjacent characters are swapped. */
    private static function oneKeystroke(string $a, string $b): bool
    {
        $diff = [];
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            if ($a[$i] !== $b[$i]) {
                $diff[] = $i;
            }
        }

        if (count($diff) === 1) {
            return true;
        }

        return count($diff) === 2
            && $diff[1] === $diff[0] + 1
            && $a[$diff[0]] === $b[$diff[1]]
            && $a[$diff[1]] === $b[$diff[0]];
    }
}
