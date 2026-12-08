<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A line of a provider document, converted to the item's unit, with its cost.
 */
class FiscalDocumentLine extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'fiscal_document_id',
        'position',
        'item_id',
        'input_quantity',
        'input_unit_id',
        'input_presentation_id',
        'quantity',
        'unit_price',
        'line_amount',
        'non_recoverable_tax_amount',
        'cost_amount',
        'unit_cost',
        'batch_id',
        'heads_treated',
        'source_description',
        'delivery_note_line_id',
        'credit_effect',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'fiscal_document_id' => 'integer',
        'position' => 'integer',
        'item_id' => 'integer',
        'input_unit_id' => 'integer',
        'input_presentation_id' => 'integer',
        'batch_id' => 'integer',
        'heads_treated' => 'integer',
        'delivery_note_line_id' => 'integer',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withoutGlobalScopes();
    }

    public function inputUnit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'input_unit_id')->withoutGlobalScopes();
    }

    public function inputPresentation(): BelongsTo
    {
        return $this->belongsTo(ItemPresentation::class, 'input_presentation_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class)->withoutGlobalScopes();
    }

    /** The delivery-note line an invoice line was converted from (delivery C, DC5). */
    public function deliveryNoteLine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'delivery_note_line_id')->withoutGlobalScopes();
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class, 'fiscal_document_id')->withoutGlobalScopes();
    }

    /** The lot an unvalued delivery-note line opened (delivery C, model 2.2). */
    public function unvaluedLot(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(StockUnvaluedLot::class, 'delivery_note_line_id')->withoutGlobalScopes();
    }

    /** A credit note PRICE line: the PRICE_CREDIT line that lowered the cost (delivery J). */
    public function priceCredit(): HasOne
    {
        return $this->hasOne(ItemDocumentLine::class, 'fiscal_document_line_id')->withoutGlobalScopes()
            ->whereHas('document', fn ($q) => $q->withoutGlobalScopes()->where('type', 'PRICE_CREDIT'))
            ->with('document');
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(FiscalDocumentLineTax::class)->withoutGlobalScopes()->orderBy('id');
    }
}
