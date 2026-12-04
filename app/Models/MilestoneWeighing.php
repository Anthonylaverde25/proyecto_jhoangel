<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** The birth or weaning weight of one calf: weighed, pending or lost (see the migration). */
class MilestoneWeighing extends Model
{
    use BelongsToCompany;

    protected $table = 'milestone_weighings';

    protected $fillable = [
        'company_id',
        'caravan_id',
        'milestone',
        'event_date',
        'weaning_order_id',
        'birth_order_id',
        'status',
        'caravan_weight_id',
        'weighed_on',
        'elapsed_days',
        'stage',
        'expired_on',
        'incident_id',
        'expiry_incident_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'caravan_id' => 'integer',
        'event_date' => 'date',
        'weaning_order_id' => 'integer',
        'birth_order_id' => 'integer',
        'caravan_weight_id' => 'integer',
        'weighed_on' => 'date',
        'elapsed_days' => 'integer',
        'expired_on' => 'date',
        'incident_id' => 'integer',
        'expiry_incident_id' => 'integer',
    ];
}
