<?php

declare(strict_types=1);

namespace App\Application\Services\FiscalDocuments;

use App\Application\DTOs\ReadFiscalHeader;
use App\Core\Entities\FiscalDocumentEntity;
use App\Core\Entities\FiscalDocumentTypeEntity;
use App\Core\Enums\FiscalDocumentKind;
use App\Core\Interfaces\IFiscalCatalogRepository;
use App\Core\Interfaces\IFiscalDocumentRepository;
use App\Core\Interfaces\IPartnerRepository;
use App\Core\ValueObjects\FiscalIssuerRead;
use App\Core\ValueObjects\PrintedFiscalHeader;
use App\Core\ValueObjects\ReadHeaderField;

/**
 * Compares the printed header with the ARCA QR, field by field (Delivery H, D1-D4), resolves the
 * type of each source against the catalog and looks for the same document already registered (D7).
 * It never picks a value: the sheet preselects the QR's and the user decides on a difference
 * (AGENTS.md §5.D).
 */
final class FiscalHeaderResolver
{
    /** ARCA document type of the receiver: 80 = CUIT. */
    private const DOC_TYPE_CUIT = 80;

    public function __construct(
        private readonly IFiscalCatalogRepository $catalog,
        private readonly IFiscalDocumentRepository $documents,
        private readonly IPartnerRepository $providers,
    ) {
    }

    public function resolve(FiscalIssuerRead $read, ?int $providerId, int $companyId): ?ReadFiscalHeader
    {
        $qr = $read->qr;
        $printed = $read->printedHeader;
        if ($qr === null && ($printed === null || $printed->isEmpty())) {
            return null;
        }

        $types = $this->catalog->documentTypes(true);
        $qrTypeCode = is_numeric($qr['type_code'] ?? null) ? (int) $qr['type_code'] : null;
        $qrType = $qrTypeCode !== null ? $this->byArcaCode($types, $qrTypeCode) : null;
        $printedType = $printed !== null ? $this->printedType($types, $printed) : null;

        $type = ReadHeaderField::compare($qrType?->id, $printedType?->id);
        $pointOfSale = ReadHeaderField::compare($this->int($qr['point_of_sale'] ?? null), $printed?->pointOfSale);
        $number = ReadHeaderField::compare($this->int($qr['number'] ?? null), $printed?->number);
        $issuedAt = ReadHeaderField::compare($this->date($qr['issued_at'] ?? null), $printed?->issuedAt);
        $issuerCuit = ReadHeaderField::compare($this->cuit($qr['cuit'] ?? null), $read->printedIssuerCuit);
        $receiverCuit = ReadHeaderField::compare(
            (int) ($qr['receiver_doc_type'] ?? 0) === self::DOC_TYPE_CUIT ? $this->cuit($qr['receiver_doc'] ?? null) : null,
            $read->printedReceiverCuit,
        );

        $amount = $qr['amount'] ?? null;

        return new ReadFiscalHeader(
            type: $type,
            pointOfSale: $pointOfSale,
            number: $number,
            issuedAt: $issuedAt,
            issuerCuit: $issuerCuit,
            receiverCuit: $receiverCuit,
            qrTypeCode: $qrTypeCode !== null && $qrType === null ? $qrTypeCode : null,
            printedTypeText: $printed !== null && $printedType === null ? $this->printedText($printed) : null,
            qrTotal: is_numeric($amount) ? number_format((float) $amount, 2, '.', '') : null,
            printedIssuerProvider: $issuerCuit->isDifferent() ? $this->providers->findByCuit((string) $issuerCuit->printed, $companyId) : null,
            duplicate: $this->duplicate($providerId, $type, $pointOfSale, $number, $companyId),
            credits: $this->credits($printed, $type, $types, $providerId, $companyId),
        );
    }

    /**
     * Delivery J: the invoices a credit note prints as credited, and the provider's invoices within
     * the period it prints instead (RG 4540/2019 art. 3). Only looked up, never chosen.
     *
     * @param list<FiscalDocumentTypeEntity> $types
     * @return array<string, mixed>|null
     */
    private function credits(?PrintedFiscalHeader $printed, ReadHeaderField $type, array $types, ?int $providerId, int $companyId): ?array
    {
        $typeId = $type->preselected();
        $kind = null;
        $letter = null;
        foreach ($types as $candidate) {
            if ($candidate->id === $typeId) {
                $kind = $candidate->kind;
                $letter = $candidate->letter;
            }
        }
        $letter ??= $printed?->letter;
        $isCreditNote = $kind === FiscalDocumentKind::CREDIT_NOTE || ($kind === null && $printed?->kind === FiscalDocumentKind::CREDIT_NOTE->value);
        if (!$isCreditNote || $printed === null || ($printed->creditedInvoices === [] && $printed->creditedPeriod === null)) {
            return null;
        }

        // ARCA (wsfev1, 10040): a credit note credits only documents of its own class (A with A, B with B).
        $registered = array_values(array_filter(
            $providerId === null ? [] : $this->documents->registeredInvoices($providerId, $companyId),
            fn (FiscalDocumentEntity $d) => $letter === null || $d->getType()->letter === null || $d->getType()->letter === $letter,
        ));
        $summary = fn (FiscalDocumentEntity $d): array => ['id' => (int) $d->getId(), 'label' => $d->label(), 'issued_at' => $d->getIssuedAt()];

        $found = [];
        foreach ($printed->creditedInvoices as $ref) {
            $match = null;
            foreach ($registered as $invoice) {
                if ($invoice->getNumber() === $ref['number']
                    && ($ref['point_of_sale'] === null || $invoice->getPointOfSale() === $ref['point_of_sale'])
                    && ($ref['letter'] === null || $invoice->getType()->letter === null || $invoice->getType()->letter === $ref['letter'])) {
                    $match = $invoice;
                    break;
                }
            }
            $found[] = [
                'label' => implode(' ', array_filter(['Factura', $ref['letter'], $ref['point_of_sale'] === null
                    ? sprintf('%08d', $ref['number'])
                    : FiscalDocumentEntity::formatNumber($ref['point_of_sale'], $ref['number'], null)])),
                'issued_at' => $ref['issued_at'],
                'invoice' => $match === null ? null : $summary($match),
            ];
        }

        $period = $printed->creditedPeriod;
        $inPeriod = $period === null ? [] : array_values(array_map($summary, array_filter(
            $registered,
            fn (FiscalDocumentEntity $d) => $d->getIssuedAt() >= $period['from'] && $d->getIssuedAt() <= $period['to'],
        )));

        return ['printed' => $found, 'period' => $period, 'in_period' => $inPeriod];
    }

    /** @param list<FiscalDocumentTypeEntity> $types */
    private function byArcaCode(array $types, int $code): ?FiscalDocumentTypeEntity
    {
        foreach ($types as $type) {
            if ($type->afipCode !== null && (int) $type->afipCode === $code) {
                return $type;
            }
        }

        return null;
    }

    /**
     * D2: the printed code first ("CÓD. 91"); without it, the printed word and letter ("REMITO" + R).
     *
     * @param list<FiscalDocumentTypeEntity> $types
     */
    private function printedType(array $types, PrintedFiscalHeader $printed): ?FiscalDocumentTypeEntity
    {
        if ($printed->typeCode !== null) {
            $byCode = $this->byArcaCode($types, $printed->typeCode);
            if ($byCode !== null) {
                return $byCode;
            }
        }
        if ($printed->kind === null) {
            return null;
        }

        $candidates = array_values(array_filter($types, fn (FiscalDocumentTypeEntity $t) => $t->kind->value === $printed->kind
            && ($t->letter === null || $printed->letter === null || $t->letter === $printed->letter)));

        // Only an unambiguous match: "FACTURA" without a letter names three types.
        return count($candidates) === 1 ? $candidates[0] : null;
    }

    private function printedText(PrintedFiscalHeader $printed): ?string
    {
        $parts = array_filter([
            $printed->kindText,
            $printed->letter,
            $printed->typeCode !== null ? sprintf('cód. %02d', $printed->typeCode) : null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** @return array{id: int, label: string, issued_at: string}|null */
    private function duplicate(?int $providerId, ReadHeaderField $type, ReadHeaderField $pointOfSale, ReadHeaderField $number, int $companyId): ?array
    {
        $typeId = $type->preselected();
        $pos = $pointOfSale->preselected();
        $num = $number->preselected();
        if ($providerId === null || $typeId === null || $pos === null || $num === null) {
            return null;
        }

        $found = $this->documents->findRegisteredDuplicate($companyId, $providerId, (int) $typeId, (int) $pos, (int) $num);

        return $found === null ? null : ['id' => (int) $found->getId(), 'label' => $found->label(), 'issued_at' => $found->getIssuedAt()];
    }

    private function int(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    private function cuit(mixed $value): ?string
    {
        $digits = is_scalar($value) ? preg_replace('/\D/', '', (string) $value) : '';

        return strlen((string) $digits) === 11 ? (string) $digits : null;
    }
}
