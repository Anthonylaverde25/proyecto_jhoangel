<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeighingOrderGroup extends Model
{
    protected $fillable = [
        'company_id', 'weighing_order_id', 'batch_id', 'category_id', 'sex', 'sequence', 'head_count', 'gross_weight', 'tare_weight', 'weighed_at',
    ];

    protected $casts = [
        'batch_id' => 'integer',
        'category_id' => 'integer',
        'sequence' => 'integer',
        'head_count' => 'integer',
        'gross_weight' => 'decimal:2',
        'tare_weight' => 'decimal:2',
        'weighed_at' => 'datetime',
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
