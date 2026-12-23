<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What a paddock was used for between two dates; ended_on null is the current one. */
class PaddockForageCover extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'paddock_id',
        'land_use',
        'started_on',
        'ended_on',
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

    public function coverForages(): HasMany
    {
        return $this->hasMany(PaddockCoverForage::class);
    }
}
