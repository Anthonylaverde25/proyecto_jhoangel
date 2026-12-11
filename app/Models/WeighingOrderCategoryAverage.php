<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeighingOrderCategoryAverage extends Model
{
    protected $fillable = [
        'company_id', 'weighing_order_id', 'batch_id', 'category_id', 'sex', 'head_count', 'average_weight', 'weighed_together',
    ];

    protected $casts = [
        'batch_id' => 'integer',
        'category_id' => 'integer',
        'weighed_together' => 'boolean',
        'head_count' => 'integer',
        'average_weight' => 'decimal:2',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'batch_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AnimalCategory::class, 'category_id');
    }
}
