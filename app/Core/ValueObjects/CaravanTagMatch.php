<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * How a said tag was found among the candidates (see CaravanTagMatcher).
 *
 * @template T of array{identification: string}
 */
final readonly class CaravanTagMatch
{
    public const EXACT = 'EXACT';
    public const NUMBER = 'NUMBER';
    public const AMBIGUOUS = 'AMBIGUOUS';
    public const NONE = 'NONE';

    /**
     * @param T|null $match the candidate found (EXACT, NUMBER)
     * @param list<T> $options the candidates to choose from (AMBIGUOUS) or the closest tags (NONE)
     */
    private function __construct(
        public string $kind,
        public ?array $match,
        public array $options,
        public int $optionCount,
    ) {
    }

    /** @param T $candidate */
    public static function exact(array $candidate): self
    {
        return new self(self::EXACT, $candidate, [], 0);
    }

    /** @param T $candidate */
    public static function byNumber(array $candidate): self
    {
        return new self(self::NUMBER, $candidate, [], 0);
    }

    /** @param list<T> $options */
    public static function ambiguous(array $options, int $total): self
    {
        return new self(self::AMBIGUOUS, null, $options, $total);
    }

    /** @param list<T> $similar */
    public static function none(array $similar): self
    {
        return new self(self::NONE, null, $similar, count($similar));
    }

    public function isFound(): bool
    {
        return $this->match !== null;
    }
}
