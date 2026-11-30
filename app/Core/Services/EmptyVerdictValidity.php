<?php

declare(strict_types=1);

namespace App\Core\Services;

/**
 * An EMPTY verdict only holds if it was given once the female stopped sharing the paddock with
 * the bulls: one scanned empty while still exposed may conceive afterwards.
 *
 * The exposure end is her recorded `exposed_until`; while it is still open, the day the exposure
 * is about to end (the closing day of the order) can be passed instead.
 */
final class EmptyVerdictValidity
{
    public static function isFinal(?string $diagnosedAt, ?string $exposedUntil, ?string $exposureEndsOn = null): bool
    {
        if ($diagnosedAt === null) {
            return false;
        }

        $end = $exposedUntil ?? $exposureEndsOn;
        if ($end === null) {
            return false;
        }

        return substr($diagnosedAt, 0, 10) >= substr($end, 0, 10);
    }

    /**
     * AI without repaso bulls (semen S-B, IA11): the straws are the only exposure, so an empty
     * scanned on or after her last insemination is final. A new insemination makes it pending again.
     */
    public static function isFinalAfterInsemination(?string $diagnosedAt, ?string $lastInseminationOn): bool
    {
        if ($diagnosedAt === null || $lastInseminationOn === null) {
            return false;
        }

        return substr($diagnosedAt, 0, 10) >= substr($lastInseminationOn, 0, 10);
    }

    /**
     * The day from which an empty of hers can be trusted: a pregnancy conceived on her last day
     * with the bull (or her last insemination) is detectable by palpation only `$days` later.
     */
    public static function confirmFrom(?string $lastServedOn, int $days): ?string
    {
        if ($lastServedOn === null) {
            return null;
        }

        return (new \DateTimeImmutable(substr($lastServedOn, 0, 10)))->modify("+{$days} days")->format('Y-m-d');
    }

    /** A final empty scanned before that day: it may be an early pregnancy, to be scanned again. */
    public static function isToConfirm(?string $diagnosedAt, ?string $confirmFrom): bool
    {
        return $diagnosedAt !== null && $confirmFrom !== null && substr($diagnosedAt, 0, 10) < $confirmFrom;
    }
}
