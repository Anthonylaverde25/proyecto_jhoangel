<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Enums\CreditEffect;
use App\Core\ValueObjects\Decimal;
use App\Core\Entities\FiscalDocumentEntity;
use App\Core\Entities\FiscalDocumentLineEntity;
use App\Core\Entities\FiscalDocumentTaxEntity;
use App\Core\Enums\FiscalDocumentStatus;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalDocumentLineTax;
use App\Models\FiscalDocumentTax;

final class FiscalDocumentMapper
{
    public static function toEntity(FiscalDocument $model): FiscalDocumentEntity
    {
        $lines = $model->relationLoaded('lines')
            ? $model->lines->map(fn (FiscalDocumentLine $line) => self::lineToEntity($line))->values()->all()
            : [];
        $documentTaxes = $model->relationLoaded('documentTaxes')
            ? $model->documentTaxes->map(fn (FiscalDocumentTax $tax) => self::documentTaxToEntity($tax))->values()->all()
            : [];
        $operation = $model->relationLoaded('stockOperation') ? $model->stockOperation : null;
        $credited = $model->relationLoaded('creditedInvoices') ? $model->creditedInvoices : collect();
        $invoicedBy = $model->relationLoaded('invoicedBy') ? $model->invoicedBy : null;

        return new FiscalDocumentEntity(
            (int) $model->id,
            (int) $model->company_id,
            (int) $model->provider_id,
            FiscalCatalogMapper::typeToEntity($model->type),
            $model->point_of_sale,
            $model->number,
            $model->reference,
            $model->issued_at->format('Y-m-d'),
            $credited->map(fn (FiscalDocument $invoice) => (int) $invoice->id)->values()->all(),
            DecimalColumn::readNullable($model->lines_amount, 4),
            DecimalColumn::readNullable($model->line_taxes_amount, 4),
            DecimalColumn::readNullable($model->document_taxes_amount, 4),
            DecimalColumn::readNullable($model->total_amount, 4),
            DecimalColumn::readNullable($model->declared_total, 4),
            $lines,
            $documentTaxes,
            FiscalDocumentStatus::from($model->status),
            $model->void_reason,
            $model->voided_at?->toIso8601String(),
            $model->notes,
            $model->idempotency_key,
            $model->created_by,
            $model->relationLoaded('provider') ? $model->provider?->name : null,
            $model->relationLoaded('creator') ? $model->creator?->name : null,
            $model->created_at?->toIso8601String(),
            $credited->map(fn (FiscalDocument $invoice) => [
                'id' => (int) $invoice->id,
                'label' => self::label($invoice),
                'issued_at' => $invoice->issued_at->format('Y-m-d'),
            ])->values()->all(),
            $operation?->id,
            $operation?->number,
            $model->is_valued,
            $model->invoiced_by_document_id,
            $invoicedBy === null ? null : self::label($invoicedBy),
            $model->relationLoaded('deliveryNotes')
                ? $model->deliveryNotes->sortBy('id')->map(fn (FiscalDocument $note) => [
                    'id' => (int) $note->id,
                    'label' => self::label($note),
                    'issued_at' => $note->issued_at->format('Y-m-d'),
                    'is_valued' => (bool) $note->is_valued,
                ])->values()->all()
                : [],
            [],
            $model->relationLoaded('provider') ? $model->provider?->cuit : null,
            $model->relationLoaded('provider') ? $model->provider?->location : null,
            is_array($model->read_discrepancies) ? array_values($model->read_discrepancies) : [],
            $model->relationLoaded('stockOperations')
                ? $model->stockOperations->map(fn (\App\Models\ItemDocument $operation) => [
                    'id' => (int) $operation->id,
                    'number' => (int) $operation->number,
                    'type' => (string) $operation->type,
                ])->values()->all()
                : [],
        );
    }

    /** "Remito 0001-00000123". */
    public static function label(FiscalDocument $model): string
    {
        return $model->type->name . ' ' . FiscalDocumentEntity::formatNumber($model->point_of_sale, $model->number, $model->reference);
    }

    public static function lineToEntity(FiscalDocumentLine $model): FiscalDocumentLineEntity
    {
        $item = $model->relationLoaded('item') ? $model->item : null;
        $unit = $item !== null && $item->relationLoaded('unit') ? $item->unit : null;
        $deliveryLine = $model->relationLoaded('deliveryNoteLine') ? $model->deliveryNoteLine : null;
        $lot = $model->relationLoaded('unvaluedLot') ? $model->unvaluedLot : null;
        $taxes = $model->relationLoaded('taxes')
            ? $model->taxes->map(fn (FiscalDocumentLineTax $tax) => self::lineTaxToEntity($tax))->values()->all()
            : [];

        return new FiscalDocumentLineEntity(
            (int) $model->position,
            (int) $model->item_id,
            DecimalColumn::read($model->input_quantity, 4),
            $model->input_unit_id,
            $model->input_presentation_id,
            DecimalColumn::read($model->quantity, 4),
            DecimalColumn::readNullable($model->unit_price, 6),
            DecimalColumn::readNullable($model->line_amount, 4),
            DecimalColumn::read($model->non_recoverable_tax_amount, 4),
            DecimalColumn::readNullable($model->cost_amount, 4),
            DecimalColumn::readNullable($model->unit_cost, 6),
            $model->batch_id,
            $model->heads_treated,
            $taxes,
            (bool) ($item?->track_stock ?? false),
            (int) $model->id,
            $item?->name,
            $unit?->symbol,
            self::inputLabel($model),
            $model->relationLoaded('batch') ? $model->batch?->name : null,
            $model->delivery_note_line_id,
            $deliveryLine !== null && $deliveryLine->relationLoaded('document') ? self::label($deliveryLine->document) : null,
            $lot === null ? null : [
                'status' => $lot->status,
                'quantity' => DecimalColumn::read($lot->quantity, 4),
                'remaining_quantity' => DecimalColumn::read($lot->remaining_quantity, 4),
                'valued_unit_cost' => DecimalColumn::readNullable($lot->valued_unit_cost, 6),
            ],
            $item?->code,
            $model->source_description,
            CreditEffect::tryFrom((string) $model->credit_effect),
            self::priceCredit($model),
        );
    }

    /**
     * The departed quantity is the part of the credited quantity that had already left the warehouse
     * (consumed, returned or moved), in the item's unit: the unabsorbed share of the line.
     *
     * @return array{absorbed: string, unabsorbed: ?string, departed_quantity: ?string, warehouse_id: int, operation: array{id: int, number: int}|null}|null
     */
    private static function priceCredit(FiscalDocumentLine $model): ?array
    {
        $line = $model->relationLoaded('priceCredit') ? $model->priceCredit : null;
        if ($line === null) {
            return null;
        }

        $absorbed = Decimal::of(DecimalColumn::read($line->total_cost, 4));
        $unabsorbed = DecimalColumn::readNullable($line->unabsorbed_cost, 4);
        $total = $unabsorbed === null ? $absorbed : $absorbed->add(Decimal::of($unabsorbed));
        $departed = $unabsorbed === null || !$total->isPositive() ? null
            : Decimal::of(DecimalColumn::read($model->quantity, 4))->mul(Decimal::of($unabsorbed))->div($total)->toScale(4);

        return [
            'absorbed' => $absorbed->toScale(4),
            'unabsorbed' => $unabsorbed,
            'departed_quantity' => $departed,
            'warehouse_id' => (int) $line->document?->warehouse_id,
            // Its own stock operation (PRICE_CREDIT): no units move, only value.
            'operation' => $line->document === null ? null
                : ['id' => (int) $line->document->id, 'number' => (int) $line->document->number],
        ];
    }

    /** What the paper says the quantity was in: the presentation's name or the unit's symbol. */
    public static function inputLabel(FiscalDocumentLine|\App\Models\ItemDocumentLine $model): ?string
    {
        if ($model->input_presentation_id !== null) {
            return $model->relationLoaded('inputPresentation') ? $model->inputPresentation?->name : null;
        }

        return $model->relationLoaded('inputUnit') ? $model->inputUnit?->symbol : null;
    }

    private static function lineTaxToEntity(FiscalDocumentLineTax $model): FiscalDocumentTaxEntity
    {
        return new FiscalDocumentTaxEntity(
            (int) $model->tax_id,
            $model->tax->code,
            $model->tax->name,
            $model->tax_rate_id,
            $model->tax_rate_id !== null ? $model->taxRate?->name : null,
            DecimalColumn::readNullable($model->rate, 4),
            DecimalColumn::readNullable($model->taxable_base, 4),
            DecimalColumn::read($model->amount, 4),
            (bool) $model->is_recoverable,
            (int) $model->id,
        );
    }

    private static function documentTaxToEntity(FiscalDocumentTax $model): FiscalDocumentTaxEntity
    {
        return new FiscalDocumentTaxEntity(
            (int) $model->tax_id,
            $model->tax->code,
            $model->tax->name,
            null,
            null,
            DecimalColumn::readNullable($model->rate, 4),
            DecimalColumn::readNullable($model->taxable_base, 4),
            DecimalColumn::read($model->amount, 4),
            (bool) $model->is_recoverable,
            (int) $model->id,
        );
    }
}
