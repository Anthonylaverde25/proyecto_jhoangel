<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One animal category (optionally narrowed to a subcategory and to a sex) a batch type receives.
 */
class BatchTypeCategory extends Model
{
    protected $fillable = [
        'batch_type_id',
        'animal_category_id',
        'animal_subcategory_id',
        'sex',
    ];

    protected $casts = [
        'batch_type_id' => 'integer',
        'animal_category_id' => 'integer',
        'animal_subcategory_id' => 'integer',
    ];

    public function batchType(): BelongsTo
    {
        return $this->belongsTo(BatchType::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AnimalCategory::class, 'animal_category_id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(AnimalSubcategory::class, 'animal_subcategory_id');
    }
}
