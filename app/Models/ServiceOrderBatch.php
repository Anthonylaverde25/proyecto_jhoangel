<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A batch a service order serves between two dates; served_until null = still served.
 */
class ServiceOrderBatch extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'service_order_id',
        'batch_id',
        'served_from',
        'served_until',
        'joined_after_start',
        'exit_reason',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'service_order_id' => 'integer',
        'batch_id' => 'integer',
        'served_from' => 'date:Y-m-d',
        'served_until' => 'date:Y-m-d',
        'joined_after_start' => 'boolean',
    ];

    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }
}
