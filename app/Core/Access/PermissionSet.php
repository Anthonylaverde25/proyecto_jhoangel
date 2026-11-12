<?php

declare(strict_types=1);

namespace App\Core\Access;

/**
 * The effective permissions of one member in one company (role ∪ granted, already resolved).
 *
 * Implication: any action on a submodule implies seeing it (`commercial.sales.write` ⇒
 * `commercial.sales.view`), so "operate but not see" cannot exist. It is resolved here, once,
 * instead of being repeated in the matrix.
 */
final readonly class PermissionSet
{
    /** @var array<string, true> */
    private array $codes;

    /** @param iterable<string> $codes */
    public function __construct(iterable $codes)
    {
        $set = [];

        foreach ($codes as $code) {
            $set[$code] = true;

            $parts = explode('.', $code);
            if (count($parts) === 3 && $parts[2] !== 'view') {
                $set["{$parts[0]}.{$parts[1]}.view"] = true;
            }
        }

        ksort($set);
        $this->codes = $set;
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public function has(string $code): bool
    {
        return isset($this->codes[$code]);
    }

    public function hasAny(string ...$codes): bool
    {
        foreach ($codes as $code) {
            if ($this->has($code)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function toArray(): array
    {
        return array_keys($this->codes);
    }
}
