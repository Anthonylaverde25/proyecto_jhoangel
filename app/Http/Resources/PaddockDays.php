<?php

declare(strict_types=1);

namespace App\Http\Resources;

/** Whole days between two calendar dates (Y-m-d). */
final class PaddockDays
{
    public static function between(string $from, string $to): int
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);

        return $start && $end ? max(0, (int) $start->diff($end)->format('%r%a')) : 0;
    }

    public static function since(?string $date): ?int
    {
        return $date === null ? null : self::between($date, now()->toDateString());
    }
}
