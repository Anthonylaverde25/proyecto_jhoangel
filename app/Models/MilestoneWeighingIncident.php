<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A problem with the birth or weaning weighing (OPEN -> RESOLVED with a note). */
class MilestoneWeighingIncident extends Model
{
    use BelongsToCompany;

    protected $table = 'milestone_weighing_incidents';

    protected $fillable = [
        'company_id',
        'milestone',
        'weaning_order_id',
        'birth_order_id',
        'type',
        'detail',
        'status',
        'resolution',
        'resolved_by_user_id',
        'resolved_at',
        'raised_by_user_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'weaning_order_id' => 'integer',
        'birth_order_id' => 'integer',
        'resolved_by_user_id' => 'integer',
        'resolved_at' => 'datetime',
        'raised_by_user_id' => 'integer',
    ];
}
