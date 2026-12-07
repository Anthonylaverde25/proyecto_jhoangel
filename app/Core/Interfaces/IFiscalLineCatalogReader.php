<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\CatalogUnit;
use App\Core\ValueObjects\FiscalCatalogItem;
use App\Core\ValueObjects\ItemInputChoices;

/**
 * Read side of the line matching (Delivery G): the active catalog, the provider's items and the VAT
 * rates by code.
 */
interface IFiscalLineCatalogReader
{
    /** @return list<FiscalCatalogItem> active items, with their active presentations, in one query each. */
    public function activeItems(int $companyId): array;

    /** @return list<int> items linked to the provider in item_provider. */
    public function itemIdsOfProvider(int $providerId, int $companyId): array;

    /** @return array<string, int> VAT tax_rates in force, id by code. */
    public function vatRateIdsByCode(): array;

    /**
     * Delivery I: the unit and active presentations of each item.
     *
     * @param list<int> $itemIds
     * @return array<int, ItemInputChoices> by item id
     */
    public function inputChoices(array $itemIds, int $companyId): array;

    /** @return array<string, CatalogUnit> the company's active units, by code. */
    public function units(int $companyId): array;
}
