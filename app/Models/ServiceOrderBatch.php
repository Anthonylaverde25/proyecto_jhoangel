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

    /**
     * The served-batch row of an order written straight to the database (seeders, tests), read
     * from its status and dates: planned before it starts, running while APPROVED, ended with its
     * end date afterwards. The use cases write their rows themselves.
     */
    public static function forOrder(ServiceOrder $order, int $batchId): self
    {
        $status = (string) $order->status;
        $day = static fn ($value): ?string => $value === null ? null : substr($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value, 0, 10);
        $from = in_array($status, ['DRAFT', 'PLANNED'], true) ? null : ($day($order->actual_start_date) ?? $day($order->planned_start_date));
        $ended = $from !== null && $status !== 'APPROVED';
        $until = $ended ? ($day($order->actual_end_date) ?? $day($order->planned_end_date) ?? $from) : null;

        return self::withoutGlobalScopes()->create([
            'company_id' => $order->company_id,
            'service_order_id' => $order->id,
            'batch_id' => $batchId,
            'served_from' => $from,
            'served_until' => $until,
            'exit_reason' => $until === null ? null : ($status === 'BULLS_WITHDRAWN' ? 'BULLS_WITHDRAWN' : 'SERVICE_CLOSED'),
        ]);
    }
}
