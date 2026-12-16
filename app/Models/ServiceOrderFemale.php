<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceOrderFemale extends Model
{
    use BelongsToCompany;

    protected $table = 'service_order_females';

    protected $fillable = [
        'company_id',
        'service_order_id',
        'female_caravan_id',
        'exposed_batch_id',
        'assigned_male_caravan_id',
        'snapshot_entry_weight',
        'snapshot_body_condition',
        'reproductive_status',
        'diagnosed_at',
        'diagnosed_by_user_id',
        'gestation_id',
        'not_diagnosed_reason',
        'not_diagnosed_notes',
        'exposed_from',
        'exposed_until',
        'exit_reason',
        'joined_after_start',
        'entry_kind',
        'planned_semen_item_id',
        'not_inseminated_reason',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'service_order_id' => 'integer',
        'female_caravan_id' => 'integer',
        'exposed_batch_id' => 'integer',
        'assigned_male_caravan_id' => 'integer',
        'snapshot_entry_weight' => 'float',
        'snapshot_body_condition' => 'float',
        'diagnosed_at' => 'date:Y-m-d',
        'diagnosed_by_user_id' => 'integer',
        'gestation_id' => 'integer',
        'exposed_from' => 'date:Y-m-d',
        'exposed_until' => 'date:Y-m-d',
        'joined_after_start' => 'boolean',
        'planned_semen_item_id' => 'integer',
    ];

    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function femaleCaravan(): BelongsTo
    {
        return $this->belongsTo(Caravan::class, 'female_caravan_id');
    }

    public function assignedMaleCaravan(): BelongsTo
    {
        return $this->belongsTo(Caravan::class, 'assigned_male_caravan_id');
    }
}
