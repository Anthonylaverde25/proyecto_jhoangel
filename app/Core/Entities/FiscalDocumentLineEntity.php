<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\CreditEffect;

/**
 * A line of a provider document, as on paper and converted to the item's unit. Its cost is its
 * amount plus its non-recoverable taxes (DS5, DS17). Services and non-stock articles carry the batch
 * that received them (D22).
 */
final readonly class FiscalDocumentLineEntity
{
    /** @param list<FiscalDocumentTaxEntity> $taxes */
    public function __construct(
        public int $position,
        public int $itemId,
        public string $inputQuantity,
        public ?int $inputUnitId,
        public ?int $inputPresentationId,
        public string $quantity,
        /** The four amounts are null together, only on an unvalued delivery note (delivery C, H1). */
        public ?string $unitPrice,
        public ?string $lineAmount,
        public string $nonRecoverableTaxAmount,
        public ?string $costAmount,
        public ?string $unitCost,
        public ?int $batchId,
        public ?int $headsTreated,
        public array $taxes,
        /** Whether the item counts in a warehouse: its stock operation takes only these lines. */
        public bool $tracksStock,
        public ?int $id = null,
        public ?string $itemName = null,
        public ?string $itemUnitSymbol = null,
        public ?string $inputLabel = null,
        public ?string $batchName = null,
        /** The delivery-note line an invoice line was converted from (DC5). */
        public ?int $deliveryNoteLineId = null,
        /** "Remito 0001-00000123", for that line. */
        public ?string $deliveryNoteLabel = null,
        /** Delivery-note lines without price: their lot, as array{status, quantity, remaining_quantity}. */
        public ?array $unvaluedLot = null,
        public ?string $itemCode = null,
        /** What the provider's paper said, when the line was read from an image (Delivery G). */
        public ?string $sourceDescription = null,
        /** Credit notes only, on stocked items: whether the goods went back or only the price changed (H2). */
        public ?CreditEffect $creditEffect = null,
        /** A PRICE line once registered: array{absorbed: string, unabsorbed: ?string, departed_quantity: ?string, warehouse_id: int, operation: ?array{id: int, number: int}}. */
        public ?array $priceCredit = null,
    ) {
    }

    public function vat(): ?FiscalDocumentTaxEntity
    {
        foreach ($this->taxes as $tax) {
            if ($tax->taxCode === TaxEntity::VAT) {
                return $tax;
            }
        }

        return null;
    }
}
