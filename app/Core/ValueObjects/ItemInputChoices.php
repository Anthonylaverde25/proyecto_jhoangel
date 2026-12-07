<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * What a line of an item can be loaded in (Delivery I): the item's unit and its active presentations.
 * The other units of the same dimension come from the company's catalog.
 */
final readonly class ItemInputChoices
{
    /**
     * @param list<array{id: int, name: string, factor: string}> $presentations factor = item units in one.
     */
    public function __construct(
        public int $itemId,
        public ?CatalogUnit $unit,
        public array $presentations,
    ) {
    }
}
