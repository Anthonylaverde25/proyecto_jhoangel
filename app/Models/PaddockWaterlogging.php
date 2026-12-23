<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One time a paddock was under water; ended_on null = it still is. */
class PaddockWaterlogging extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'paddock_id',
        'extent',
        'started_on',
        'ended_on',
        'area_ha',
        'notes',
        'recorded_by_user_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'paddock_id' => 'integer',
        'recorded_by_user_id' => 'integer',
        'started_on' => 'date:Y-m-d',
        'ended_on' => 'date:Y-m-d',
    ];
}
