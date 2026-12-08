<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Core\Entities\PartnerEntity;
use App\Core\ValueObjects\ReadHeaderField;

/**
 * The header of a document read from an image, field by field and per source (Delivery H): the
 * printed header against the ARCA QR, with the type already resolved against the catalog. Nothing
 * here is chosen: a DIFFERENT field is shown with both values and the user decides (AGENTS.md §5.D).
 */
final readonly class ReadFiscalHeader
{
    public function __construct(
        /** Values are fiscal_document_types ids. */
        public ReadHeaderField $type,
        public ReadHeaderField $pointOfSale,
        public ReadHeaderField $number,
        /** Values are Y-m-d. */
        public ReadHeaderField $issuedAt,
        public ReadHeaderField $issuerCuit,
        public ReadHeaderField $receiverCuit,
        /** The QR's type code, when it names no type of the catalog. */
        public ?int $qrTypeCode,
        /** What was printed ("REMITO · R · cód. 91"), when it names no type of the catalog. */
        public ?string $printedTypeText,
        /** The total amount the QR carries, 2 decimals. */
        public ?string $qrTotal,
        /** The provider of the printed issuer CUIT, when it differs from the QR's (D4). */
        public ?PartnerEntity $printedIssuerProvider,
        /** The same document already registered (D7): array{id: int, label: string, issued_at: string}. */
        public ?array $duplicate,
        /**
         * Delivery J: what a credit note prints as credited, looked up among the provider's registered
         * invoices. Nothing is chosen here: the sheet preselects the invoices found and the user decides.
         * array{printed: list<array{label: string, invoice: ?array{id: int, label: string, issued_at: string}}>,
         *       period: ?array{from: string, to: string}, in_period: list<array{id: int, label: string, issued_at: string}>}
         */
        public ?array $credits = null,
    ) {
    }

    /** @return list<string> */
    public function differentFields(): array
    {
        $fields = [
            'type' => $this->type, 'point_of_sale' => $this->pointOfSale, 'number' => $this->number,
            'issued_at' => $this->issuedAt, 'issuer_cuit' => $this->issuerCuit, 'receiver_cuit' => $this->receiverCuit,
        ];

        return array_keys(array_filter($fields, fn (ReadHeaderField $f) => $f->isDifferent()));
    }
}
