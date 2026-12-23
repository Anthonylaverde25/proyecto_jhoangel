<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** How salty the water table of a paddock was on one day. */
class PaddockWaterTableSalinity extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'paddock_id',
        'sampled_on',
        'salinity_ds_m',
        'notes',
        'recorded_by_user_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'paddock_id' => 'integer',
        'recorded_by_user_id' => 'integer',
        'sampled_on' => 'date:Y-m-d',
    ];
}
