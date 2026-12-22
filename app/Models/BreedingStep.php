<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pregnant females that became Cría: transferred to a batch, or with the whole batch. */
class BreedingStep extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'kind',
        'source_batch_id',
        'target_batch_id',
        'stepped_on',
        'from_activity_id',
        'to_activity_id',
        'from_batch_type_id',
        'last_movement_id',
        'service_order_id',
        'transfer_order_id',
        'recorded_by_user_id',
        'voided_at',
        'voided_by_user_id',
        'void_reason',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'source_batch_id' => 'integer',
        'target_batch_id' => 'integer',
        'stepped_on' => 'date:Y-m-d',
        'from_activity_id' => 'integer',
        'to_activity_id' => 'integer',
        'from_batch_type_id' => 'integer',
        'last_movement_id' => 'integer',
        'service_order_id' => 'integer',
        'transfer_order_id' => 'integer',
        'recorded_by_user_id' => 'integer',
        'voided_at' => 'datetime',
        'voided_by_user_id' => 'integer',
    ];

    public function animals(): HasMany
    {
        return $this->hasMany(BreedingStepAnimal::class);
    }

    public function fromActivity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'from_activity_id');
    }

    public function sourceBatch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'source_batch_id');
    }

    public function targetBatch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'target_batch_id');
    }
}
