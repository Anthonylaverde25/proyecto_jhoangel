<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * One header field of a document read from an image, as each source gave it (Delivery H). It
 * never picks: when both sources read it and disagree the field is DIFFERENT, and the user decides
 * (AGENTS.md §5.D). The QR value is the one preselected, as an exact decoding.
 */
final readonly class ReadHeaderField
{
    public const MATCH = 'MATCH';
    public const DIFFERENT = 'DIFFERENT';
    public const QR_ONLY = 'QR_ONLY';
    public const PRINTED_ONLY = 'PRINTED_ONLY';
    public const NONE = 'NONE';

    public function __construct(
        public int|string|null $qr,
        public int|string|null $printed,
        public string $status,
    ) {
    }

    public static function compare(int|string|null $qr, int|string|null $printed): self
    {
        $status = match (true) {
            $qr !== null && $printed !== null => (string) $qr === (string) $printed ? self::MATCH : self::DIFFERENT,
            $qr !== null => self::QR_ONLY,
            $printed !== null => self::PRINTED_ONLY,
            default => self::NONE,
        };

        return new self($qr, $printed, $status);
    }

    /** The value preselected on the sheet: the QR's when there is one, otherwise the printed one. */
    public function preselected(): int|string|null
    {
        return $this->qr ?? $this->printed;
    }

    public function isDifferent(): bool
    {
        return $this->status === self::DIFFERENT;
    }
}
