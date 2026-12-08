<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Application\DTOs\ProviderRecognition;
use App\Application\DTOs\ReadFiscalHeader;
use App\Core\ValueObjects\PaperUnit;
use App\Core\ValueObjects\ReadHeaderField;
use App\Application\DTOs\ResolvedFiscalLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read ProviderRecognition $resource
 */
class ProviderRecognitionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $recognition = $this->resource;
        $read = $recognition->read;

        return [
            'status' => $recognition->status,
            'reason' => $recognition->reason,
            'provider' => $recognition->provider !== null ? (new PartnerResource($recognition->provider))->resolve($request) : null,
            'issuer' => [
                'cuit' => $read->issuerCuit,
                'source' => $read->issuerCuitSource,
                'discrepancy_cuit' => $read->discrepancyCuit,
                'name' => $read->issuerName,
                'legal_name' => $read->issuerLegalName,
                'address' => $read->issuerAddress,
                'vat_condition' => $read->issuerVatCondition,
            ],
            'suggested_cuit' => $recognition->suggestedCuit,
            'receiver' => $read->receiverCuit !== null
                ? ['cuit' => $read->receiverCuit, 'source' => $read->receiverCuitSource]
                : null,
            'receiver_mismatch' => $recognition->receiverMismatch,
            'company_cuit' => $recognition->companyCuit,
            'company_cuit_missing' => $recognition->companyCuitMissing(),
            'lines' => array_map(fn (ResolvedFiscalLine $line) => [
                'position' => $line->read->position,
                'code' => $line->read->code,
                'description' => $line->read->description,
                'quantity' => $line->read->quantity,
                'unit_price' => $line->read->unitPrice,
                'vat_rate_code' => $line->read->vatRateCode,
                'vat_tax_rate_id' => $line->vatTaxRateId,
                'resolution' => [
                    'source' => $line->source,
                    'level' => $line->level,
                    'item_id' => $line->itemId,
                    'reason' => $line->reason,
                    'suggested_item_id' => $line->suggestedItemId,
                    'note' => $line->note,
                ],
                'paper_unit' => $this->paperUnit($line->read->paperUnit),
                // Delivery J: RETURN | PRICE | FINANCIAL from the line's words (credit notes only).
                'credit_hint' => $line->read->creditHint,
                'input' => $line->unit !== null ? [
                    'status' => $line->unit->status,
                    'basis' => $line->unit->basis,
                    'kind' => $line->unit->kind,
                    'id' => $line->unit->id,
                    'reason' => $line->unit->reason,
                    'candidates' => $line->unit->candidates,
                ] : null,
            ], $recognition->lines),
            'header' => $recognition->header !== null ? $this->header($recognition->header, $request) : null,
            'qr' => $read->qr,
            'vision_error' => $read->visionError,
            'model' => $read->model,
            'latency_ms' => $read->latencyMs,
        ];
    }

    /** @return array<string, mixed>|null What the paper says about the unit (Delivery I). */
    private function paperUnit(?PaperUnit $unit): ?array
    {
        if ($unit === null) {
            return null;
        }

        return [
            'printed' => $unit->printedText,
            'described' => $unit->describedText,
            'content' => $unit->contentQuantity !== null
                ? ['quantity' => $unit->contentQuantity, 'code' => $unit->contentCode]
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function header(ReadFiscalHeader $header, Request $request): array
    {
        $field = static fn (ReadHeaderField $f): array => ['qr' => $f->qr, 'printed' => $f->printed, 'status' => $f->status];

        return [
            'type' => $field($header->type) + ['qr_code' => $header->qrTypeCode, 'printed_text' => $header->printedTypeText],
            'point_of_sale' => $field($header->pointOfSale),
            'number' => $field($header->number),
            'issued_at' => $field($header->issuedAt),
            'issuer_cuit' => $field($header->issuerCuit) + [
                'printed_provider' => $header->printedIssuerProvider !== null
                    ? (new PartnerResource($header->printedIssuerProvider))->resolve($request)
                    : null,
            ],
            'receiver_cuit' => $field($header->receiverCuit),
            'qr_total' => $header->qrTotal,
            'duplicate' => $header->duplicate,
            // Delivery J: what a credit note prints as credited, and the invoices found for it.
            'credits' => $header->credits,
        ];
    }
}
