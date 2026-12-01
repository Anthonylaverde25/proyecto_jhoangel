<?php

declare(strict_types=1);

namespace App\Core\Services;

/**
 * Extracts a WhatsApp-ready E.164 digit string (without leading '+') from a free-form staff phone.
 */
final class WhatsAppPhoneNormalizer
{
    private const MIN_DIGITS = 8;
    private const MAX_DIGITS = 15;

    public static function normalize(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        $length = strlen($digits);

        if ($length < self::MIN_DIGITS || $length > self::MAX_DIGITS) {
            return null;
        }

        return $digits;
    }
}
